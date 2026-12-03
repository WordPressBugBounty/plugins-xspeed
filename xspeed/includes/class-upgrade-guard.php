<?php
/**
 * Keep the running copy of xSpeed whole while the upgrader replaces it.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

/**
 * Loads every class of this plugin before an update, rollback or
 * upload-and-replace swaps its files.
 *
 * The request that runs the upgrader keeps executing the copy it booted
 * with after the files on disk have changed. Classes load lazily, so the
 * first one that request touches after the swap came from the OTHER
 * version: missing outright, or present without the method the running code
 * calls. Rolling 1.5.0 back to 1.4.10 died that way in the post-update purge
 * (`Asset_Combiner::with_asset_lock()` did not exist yet), and every later
 * `upgrader_process_complete` and `shutdown` listener lost its turn. (#1082)
 *
 * Guarding call sites one by one misses the next one, and a forward update
 * that renames a method breaks the same way. So the whole plugin is put in
 * memory while the old copy is still on disk, and nothing from the new copy
 * can load into this request at all.
 */
final class Upgrade_Guard {

	/**
	 * Whether this request's upgrader is replacing one of our plugins.
	 *
	 * @var bool
	 */
	private static $replacing_own_code = false;

	/**
	 * Whether every class has already been loaded in this request.
	 *
	 * @var bool
	 */
	private static $preloaded = false;

	/**
	 * Register the two upgrader filters that fire before files change.
	 *
	 * @return void
	 */
	public static function boot(): void {
		// A known update names the plugin file in hook_extra.
		add_filter( 'upgrader_pre_install', array( __CLASS__, 'on_pre_install' ), 0, 2 );
		// An uploaded zip does not; its folder is known once it is extracted.
		// This is the last filter before WordPress moves or clears the old copy.
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'on_source_selection' ), PHP_INT_MAX, 4 );
	}

	/**
	 * Preload when a known update targets one of our plugins.
	 *
	 * @param mixed $response   Filtered value, returned untouched.
	 * @param mixed $hook_extra Upgrader context.
	 * @return mixed
	 */
	public static function on_pre_install( $response, $hook_extra = array() ) {
		$extra   = is_array( $hook_extra ) ? $hook_extra : array();
		$targets = array();
		if ( isset( $extra['plugin'] ) && is_string( $extra['plugin'] ) ) {
			$targets[] = $extra['plugin'];
		}
		if ( isset( $extra['plugins'] ) && is_array( $extra['plugins'] ) ) {
			$targets = array_merge( $targets, array_filter( $extra['plugins'], 'is_string' ) );
		}

		$folders = array_map( array( __CLASS__, 'plugin_folder' ), $targets );
		if ( array() !== array_intersect( $folders, self::own_folders() ) ) {
			self::note_own_code_replaced( in_array( self::plugin_folder( plugin_basename( XSPEED_FILE ) ), $folders, true ) );
		}

		return $response;
	}

	/**
	 * Preload when the extracted package installs into one of our folders.
	 *
	 * @param mixed $source     Extracted package directory, returned untouched.
	 * @param mixed $remote_src Unused.
	 * @param mixed $upgrader   The upgrader, if supplied.
	 * @param mixed $hook_extra Upgrader context.
	 * @return mixed
	 */
	public static function on_source_selection( $source, $remote_src = '', $upgrader = null, $hook_extra = array() ) {
		unset( $remote_src );
		$extra     = is_array( $hook_extra ) ? $hook_extra : array();
		$is_plugin = ( isset( $extra['type'] ) && 'plugin' === $extra['type'] ) || $upgrader instanceof \Plugin_Upgrader;
		if ( ! $is_plugin || ! is_string( $source ) || '' === $source || is_wp_error( $source ) ) {
			return $source;
		}

		$folder = basename( rtrim( $source, '/\\' ) );
		if ( in_array( $folder, self::own_folders(), true ) ) {
			self::note_own_code_replaced( self::plugin_folder( plugin_basename( XSPEED_FILE ) ) === $folder );
		}

		return $source;
	}

	/**
	 * Whether this request replaced our code, or an add-on's that claims to be ours.
	 *
	 * Work that depends on what the NEW copy would answer (which files an
	 * add-on contributes, what a renamed setting is called) cannot be done
	 * correctly by the old copy still in memory, so it waits for the next
	 * request, which boots whichever version is now on disk.
	 *
	 * @return bool
	 */
	public static function replacing_own_code(): bool {
		return self::$replacing_own_code;
	}

	/**
	 * Load every class this plugin ships into the running request.
	 *
	 * Through the autoloaders only, never a bare require: a file whose class
	 * is already declared is then skipped instead of redeclared, which would
	 * be a fatal no try/catch can stop. A class that cannot load here (its
	 * parent belongs to a plugin that is not active, such as Query Monitor)
	 * is left out; the code that uses it checks for that plugin first.
	 *
	 * @return int Classes this call loaded.
	 */
	public static function preload(): int {
		if ( self::$preloaded ) {
			return 0;
		}
		self::$preloaded = true;

		$loaded = 0;
		foreach ( self::class_names() as $class ) {
			if ( class_exists( $class, false ) || interface_exists( $class, false ) || trait_exists( $class, false ) ) {
				continue;
			}
			try {
				if ( class_exists( $class ) || interface_exists( $class ) || trait_exists( $class ) ) {
					++$loaded;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		return $loaded;
	}

	/**
	 * Every class name the plugin's files declare, derived from the layout
	 * the autoloaders resolve: includes/class-<kebab>.php for XSpeed\<Name>,
	 * PSR-4 under includes/modules/ for XSpeed\Modules\*.
	 *
	 * @return string[]
	 */
	public static function class_names(): array {
		$dir   = rtrim( XSPEED_DIR, '/\\' ) . '/includes/';
		$names = array();

		$engines = glob( $dir . 'class-*.php' );
		foreach ( is_array( $engines ) ? $engines : array() as $file ) {
			$names[] = 'XSpeed\\' . str_replace( '-', '_', substr( basename( $file, '.php' ), 6 ) );
		}

		$modules = $dir . 'modules/';
		if ( is_dir( $modules ) ) {
			$files = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $modules, \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $files as $file ) {
				// index.php is the release build's directory-listing guard,
				// not a class; asking for it would run it.
				if ( ! $file->isFile() || 'php' !== $file->getExtension() || 'index.php' === $file->getFilename() ) {
					continue;
				}
				$relative = substr( $file->getPathname(), strlen( $modules ), -4 );
				$relative = str_replace( '\\', '/', $relative );
				// A file that is not named for a class (a shim loaded on
				// demand) has no class name to ask for.
				if ( ! preg_match( '#^[A-Za-z_][A-Za-z0-9_]*(?:/[A-Za-z_][A-Za-z0-9_]*)*$#', $relative ) ) {
					continue;
				}
				$names[] = 'XSpeed\\Modules\\' . str_replace( '/', '\\', $relative );
			}
		}

		sort( $names );
		return $names;
	}

	/**
	 * Record a replacement of our code and, for this plugin, preload it.
	 *
	 * @param bool $this_plugin Whether the package is this plugin rather than an add-on.
	 * @return void
	 */
	private static function note_own_code_replaced( bool $this_plugin ): void {
		self::$replacing_own_code = true;
		if ( $this_plugin ) {
			self::preload();
		}
	}

	/**
	 * Folders of the plugins whose replacement counts as replacing ours.
	 *
	 * @return string[]
	 */
	private static function own_folders(): array {
		return array_values( array_filter( array_map( array( __CLASS__, 'plugin_folder' ), Cache::self_update_plugins() ) ) );
	}

	/**
	 * The folder of a plugin basename (`dir/file.php` → `dir`).
	 *
	 * @param string $plugin Plugin basename.
	 * @return string
	 */
	private static function plugin_folder( string $plugin ): string {
		$folder = dirname( $plugin );
		return '.' === $folder ? '' : $folder;
	}

	/**
	 * Forget this request's state (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$replacing_own_code = false;
		self::$preloaded          = false;
	}
}
