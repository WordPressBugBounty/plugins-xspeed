<?php
/**
 * Keeps the option rows every request reads autoloaded, so a missing row
 * is known to be missing without a query.
 *
 * @package XSpeed
 */

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

/**
 * The module settings rows, the cached server type and the constant
 * overrides are read on every request. Rows the activation profile wrote
 * were not autoloaded, and a module whose settings were never saved has no
 * row at all, so with an empty object cache Plugin::prime_options() spent a
 * query on every page to fetch the first kind and learn about the second
 * (#1028).
 *
 * Once every such row is autoloaded (MARKER records that the existing rows
 * were converted), a row that is not in alloptions does not exist. Those
 * names then answer their default without a query, until the row is added.
 */
final class Option_Rows {

	/** Autoloaded once the rows below were converted. */
	public const MARKER = 'xspeed_autoload_rows';

	/** Rows outside the module prefix that are read on every request. */
	public const NAMES = array( 'xspeed_server_type', 'xspeed_overridden_constants' );

	/** @var array<string,true> Names known to have no row this request. */
	private static $absent = array();

	/** @var array<string,true> Names with the filter added. */
	private static $filtered = array();

	/** @var bool */
	private static $hooked = false;

	/** Register the write-side hooks. Called from Plugin::init(). */
	public static function boot(): void {
		// A new row of ours is autoloaded whatever its size. WordPress 6.6
		// leaves a value over 150 KB out of alloptions when no autoload is
		// given, and a module row that is not there would read as missing.
		add_filter( 'wp_default_autoload_value', array( __CLASS__, 'default_autoload' ), 10, 2 );
		// The filter above only fills in a missing autoload. A writer that
		// passes false stores a row alloptions lacks, which a converted site
		// then reads as missing: every MCP token from Connect, Rotate or the
		// read-only switch answered 401 that way (#1083). Undo it on write,
		// whoever the writer is.
		add_action( 'added_option', array( __CLASS__, 'keep_autoloaded' ) );
		add_action( 'updated_option', array( __CLASS__, 'keep_autoloaded' ) );
		add_action( 'added_option', array( __CLASS__, 'track' ) );
		add_action( 'deleted_option', array( __CLASS__, 'track' ) );
		if ( is_admin() || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
			add_action( 'plugins_loaded', array( __CLASS__, 'maybe_convert' ), 21 );
		}
	}

	/** Whether $name is one of the rows this class keeps autoloaded. */
	public static function owns( string $name ): bool {
		return 0 === strpos( $name, Settings_Manager::OPTION_PREFIX ) || in_array( $name, self::NAMES, true );
	}

	/**
	 * @param bool|null $autoload Autoload value WordPress would use.
	 * @param string    $option   Option name.
	 * @return bool|null
	 */
	public static function default_autoload( $autoload, $option ) {
		return is_string( $option ) && self::owns( $option ) ? true : $autoload;
	}

	/**
	 * Whether the existing rows were converted by this version, so the rule
	 * above holds.
	 *
	 * The marker holds the version that converted the rows and the names of
	 * the rows that exist. A marker from another version (a rollback and
	 * update again, with no admin page in between) is not trusted: until
	 * cron or an admin page converts again, pages look the rows up, and a
	 * token stored meanwhile without autoload is read (N8).
	 */
	public static function converted( array $alloptions ): bool {
		$marker = self::marker( $alloptions );
		return is_array( $marker ) && defined( 'XSPEED_VERSION' ) && ( $marker['v'] ?? '' ) === XSPEED_VERSION;
	}

	/**
	 * Whether the marker lists $name as an existing row. Such a row missing
	 * from alloptions had its autoload turned off by someone else (an option
	 * optimizer, `wp option set-autoload`), so it is read, not taken as
	 * absent (N8).
	 *
	 * @param string $name       Option name.
	 * @param array  $alloptions Autoloaded options.
	 */
	public static function listed( string $name, array $alloptions ): bool {
		$marker = self::marker( $alloptions );
		return is_array( $marker ) && isset( $marker['rows'] ) && is_array( $marker['rows'] ) && in_array( $name, $marker['rows'], true );
	}

	/**
	 * The marker as stored. alloptions holds raw values, serialized arrays
	 * included.
	 *
	 * @param array $alloptions Autoloaded options.
	 * @return mixed
	 */
	private static function marker( array $alloptions ) {
		$marker = $alloptions[ self::MARKER ] ?? null;
		if ( is_string( $marker ) && 0 === strpos( $marker, 'a:' ) ) {
			$marker = @unserialize( $marker, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- our own marker row; no objects allowed.
		}
		return $marker;
	}

	/**
	 * Keep the marker's list of rows current as rows of ours come and go.
	 *
	 * @param mixed $option Option name.
	 */
	public static function track( $option ): void {
		if ( ! is_string( $option ) || ! self::owns( $option ) ) {
			return;
		}
		$marker = get_option( self::MARKER );
		if ( ! is_array( $marker ) || ! isset( $marker['rows'] ) || ! is_array( $marker['rows'] ) ) {
			return;
		}
		$exists = 'deleted_option' !== current_action();
		$listed = in_array( $option, $marker['rows'], true );
		if ( $exists === $listed ) {
			return;
		}
		$marker['rows'] = $exists ? array_merge( $marker['rows'], array( $option ) ) : array_values( array_diff( $marker['rows'], array( $option ) ) );
		update_option( self::MARKER, $marker, true );
	}

	/**
	 * Put a row of ours that was just written back into alloptions.
	 *
	 * Costs nothing when the row is already there. Should the switch fail,
	 * the site stops answering missing rows from alloptions (MARKER goes)
	 * until an admin page converts the rows again, so a stored value is
	 * never read as its default.
	 *
	 * @param mixed $option Option name.
	 */
	public static function keep_autoloaded( $option ): void {
		if ( ! is_string( $option ) || ! self::owns( $option ) ) {
			return;
		}
		// The row exists now, whatever this request assumed at boot.
		unset( self::$absent[ $option ] );
		$alloptions = wp_load_alloptions();
		if ( isset( $alloptions[ $option ] ) ) {
			return;
		}
		if ( ! self::autoload( array( $option ) ) && self::converted( $alloptions ) ) {
			delete_option( self::MARKER );
		}
	}

	/**
	 * Autoload every existing row of ours, then record that it was done.
	 *
	 * Runs in admin and cron only, like Plugin::maybe_upgrade(); until it
	 * has, visitors' pages fetch the rows with one query as before.
	 */
	public static function maybe_convert(): void {
		$alloptions = wp_load_alloptions();
		if ( self::converted( $alloptions ) ) {
			return;
		}
		global $wpdb;
		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-time listing of our rows, uncached on purpose.
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name IN (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table name.
				$wpdb->esc_like( Settings_Manager::OPTION_PREFIX ) . '%',
				self::NAMES[0],
				self::NAMES[1]
			)
		);
		$off = array();
		foreach ( (array) $names as $name ) {
			if ( ! isset( $alloptions[ $name ] ) ) {
				$off[] = (string) $name;
			}
		}
		if ( $off && ! self::autoload( $off ) ) {
			return;
		}
		self::autoload_floor();
		update_option(
			self::MARKER,
			array(
				'v'    => defined( 'XSPEED_VERSION' ) ? XSPEED_VERSION : '',
				'rows' => array_values( array_map( 'strval', (array) $names ) ),
			),
			true
		);
	}

	/**
	 * Make the Redis object cache's generation floor an autoloaded row, creating
	 * it at 1 (what a missing row reads as) where no flush wrote it yet.
	 * The drop-in then finds it in the alloptions query instead of reading
	 * it with a query of its own after Redis lost its counter. SQL, as the
	 * drop-in writes it: the options API would go through that cache.
	 */
	private static function autoload_floor(): void {
		global $wpdb;
		if ( ( function_exists( 'is_main_site' ) && ! is_main_site() ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) ) {
			return;
		}
		$table = ( isset( $wpdb->base_prefix ) && '' !== (string) $wpdb->base_prefix ? $wpdb->base_prefix : $wpdb->prefix ) . 'options';
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the options API would route through the object cache; the table name is derived from $wpdb.
			$wpdb->prepare(
				"INSERT INTO {$table} (option_name, option_value, autoload) VALUES (%s, '1', 'yes') ON DUPLICATE KEY UPDATE autoload = 'yes'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is derived from $wpdb.
				'xspeed_oc_gen'
			)
		);
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Mark rows autoloaded.
	 *
	 * @param string[] $names Existing option names.
	 * @return bool False when a row could not be converted.
	 */
	public static function autoload( array $names ): bool {
		if ( empty( $names ) ) {
			return true;
		}
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			$done = wp_set_option_autoload_values( array_fill_keys( $names, true ) );
			foreach ( $done as $ok ) {
				if ( false === $ok ) {
					return false;
				}
			}
			return true;
		}
		// WordPress before 6.4.
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET autoload = 'yes' WHERE option_name IN ($in)", $names ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery -- core table name, one placeholder per name; caches are cleared below.
		wp_cache_delete( 'alloptions', 'options' );
		foreach ( $names as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		return false !== $ok;
	}

	/**
	 * Answer $names' defaults without a query: on a converted site each is
	 * a row of ours that alloptions lacks, so none of them exists.
	 *
	 * @param string[] $names Option names, none of them in alloptions.
	 */
	public static function mark_absent( array $names ): void {
		foreach ( $names as $name ) {
			// Answering the caller's default would skip a default_option_
			// filter that wp-admin honours (N8).
			if ( has_filter( 'default_option_' . $name ) ) {
				continue;
			}
			if ( isset( self::$filtered[ $name ] ) ) {
				self::$absent[ $name ] = true;
				continue;
			}
			self::$absent[ $name ]   = true;
			self::$filtered[ $name ] = true;
			// 'pre_option' runs for every name; a filter per name leaves the
			// other options' reads alone and works on WordPress 6.0.
			add_filter( 'pre_option_' . $name, array( __CLASS__, 'pre_option' ), PHP_INT_MAX, 3 );
		}
		if ( ! self::$hooked && $names ) {
			self::$hooked = true;
			// `add_option` too, which fires before the row is written:
			// `added_option` comes after `add_option_{$name}`, so a listener
			// there read the new row as missing. Brotli's first Enable wrote
			// its rules from the old "off" and left .htaccess without them
			// (#1128). Forgetting early is safe: a read in between looks the
			// row up as on a site that was never converted.
			add_action( 'add_option', array( __CLASS__, 'added' ) );
			add_action( 'added_option', array( __CLASS__, 'added' ) );
		}
	}

	/**
	 * @param mixed  $pre     Value an earlier filter returned, false for none.
	 * @param string $option  Option name.
	 * @param mixed  $default Default the caller passed.
	 * @return mixed
	 */
	public static function pre_option( $pre, $option, $default = false ) {
		if ( false !== $pre || ! isset( self::$absent[ $option ] ) ) {
			return $pre;
		}
		// A default of false cannot short-circuit get_option(): that read
		// goes on to the usual lookup.
		return $default;
	}

	/** A row being added during the request is read from then on. */
	public static function added( $option ): void {
		if ( is_string( $option ) ) {
			unset( self::$absent[ $option ] );
		}
	}

	/**
	 * Whether $tag has a callback other than pre_option() below. Ours
	 * answers what get_option() answers for a missing row, so code that
	 * refuses to trust filtered option reads may ignore it.
	 */
	public static function has_foreign_filter( string $tag ): bool {
		global $wp_filter;
		if ( false === has_filter( $tag ) ) {
			return false;
		}
		if ( 0 !== strpos( $tag, 'pre_option_' ) || ! isset( $wp_filter[ $tag ] ) || ! is_object( $wp_filter[ $tag ] ) || ! isset( $wp_filter[ $tag ]->callbacks ) ) {
			return true;
		}
		$ours = array( __CLASS__, 'pre_option' );
		foreach ( (array) $wp_filter[ $tag ]->callbacks as $callbacks ) {
			foreach ( (array) $callbacks as $cb ) {
				if ( ! isset( $cb['function'] ) || $cb['function'] !== $ours ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Test seam. */
	public static function reset(): void {
		self::$absent   = array();
		self::$filtered = array();
		self::$hooked   = false;
	}
}
