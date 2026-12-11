<?php
/**
 * Object_Cache_Takeover — switch the object cache from another plugin to xSpeed.
 *
 * WordPress gives every object-cache plugin the same file,
 * wp-content/object-cache.php. Overwriting it while the owner is still active
 * starts a fight we lose: W3 Total Cache writes its own file back on the next
 * wp-admin request whenever it is missing, and LiteSpeed Cache copies its own
 * over any file whose md5 differs, on its next settings save or update. Every
 * one of them deletes only its OWN file on deactivation. (#686)
 *
 * So the switch takes the owner out of the picture first, and only then
 * installs ours:
 *
 *   1. Identify the owner and refuse up front where we cannot switch safely
 *      (a hosting platform's drop-in, a must-use plugin, a plugin we have no
 *      safe way to turn off).
 *   2. Test the connection. Nothing changes until it passes.
 *   3. Back up the current file (a copy).
 *   4. Deactivate an object-cache-only plugin, or turn off just the object
 *      cache in LiteSpeed / W3TC through their own settings API.
 *   5. Remove a foreign file the owner left behind.
 *   6. Install ours (purge our namespace, wp-config block, drop-in).
 *   7. Verify ours is in place and the owner is still off.
 *   8. Any failure after step 3 puts everything back.
 *
 * A record of the switch lets xSpeed's Disable put the previous plugin back.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Object_Cache_Takeover {

	/** Site option recording the last switch, so Disable can restore it. */
	public const RECORD_OPTION = 'xspeed_oc_takeover';

	/** Deactivate the plugin; its own deactivation removes its file. */
	public const STRATEGY_DEACTIVATE = 'deactivate';

	/**
	 * Switches recorded by 1.4.x, which turned off only the plugin's object
	 * cache by saving its settings. A switch no longer picks it: the other
	 * plugin's settings are its own (AGENTS.md), so its object cache is
	 * turned off from its own screen and its file is then a leftover. It is
	 * kept so Disable can still read those records. (#994)
	 */
	public const STRATEGY_FEATURE_OFF = 'feature_off';

	/** Nobody active owns the file (a leftover); back it up and replace it. */
	public const STRATEGY_REPLACE = 'replace';

	/** Do not switch. The reason says where to turn it off instead. */
	public const STRATEGY_REFUSE = 'refuse';

	/**
	 * Plugins whose only job is the object cache. Deactivating them is the
	 * switch, and each one's deactivation removes its own drop-in.
	 *
	 * Only plugins whose cache namespace we can clear on their own are here.
	 * While xSpeed runs, the outgoing plugin's keys go stale (the switch
	 * itself leaves `active_plugins` without it in there), and restoring it
	 * onto them makes it read itself as inactive. WP Redis and Docket Cache
	 * are switched off by hand instead: their key layout is not known.
	 * (#687)
	 */
	private const OBJECT_CACHE_ONLY = array(
		'redis-cache/redis-cache.php' => 'Redis Object Cache',
	);

	/**
	 * Object-cache-only plugins whose deactivation has to be held back
	 * before it runs. The plugin keyed here deletes wp-content/object-cache.php
	 * without checking whose it is and empties the whole Redis database
	 * (FLUSHDB) when it is deactivated. Both steps honour the first two
	 * filters named here, so the switch turns them off for that one call;
	 * the file stays for us to back up and remove, and other sites on the
	 * database keep their keys. The third stops its wp_cache_flush(), also a
	 * FLUSHDB, which our own `deactivated_plugin` purge would otherwise call
	 * through its still-loaded cache in the same request. Its connection
	 * comes from WP_REDIS_CONFIG (Redis_Config_Import). (#936)
	 */
	private const GUARDED_DEACTIVATE = array(
		'object-cache-pro/object-cache-pro.php' => array( 'objectcache_allow_dropin_mod', 'objectcache_autoflush', 'pre_objectcache_flush' ),
	);

	/**
	 * Site option holding the before numbers of the last switch from a
	 * guarded plugin, its key prefix, and the clean-up offered after it.
	 */
	public const SUMMARY_OPTION = 'xspeed_oc_switch_summary';

	/**
	 * Keys of the guarded plugin's that its key sweeps leave in place, under
	 * its prefix. Without its metadata key it treats the whole database as
	 * suspect on its next boot and runs FLUSHDB, so deleting that one key
	 * (in the clean-up, or before Disable puts it back) would empty the
	 * database for every other site on it. The key holds its config and
	 * versions, not cached data. (#936)
	 */
	private const SPARED_KEYS = array( 'objectcache:meta' );

	/** PINGs averaged for the latency in the switch summary. */
	private const LATENCY_PINGS = 5;

	/** Cron hook that requests the busiest pages once a switch is done. */
	public const WARM_HOOK = 'xspeed_oc_switch_warm';

	/** Pages the warm-up after a switch requests, at most. */
	public const WARM_LIMIT = 10;

	/** Seconds the warm-up may spend before it stops. */
	private const WARM_BUDGET = 60;

	/** Seconds after the switch the warm-up starts. */
	private const WARM_DELAY = 15;

	/**
	 * Multi-feature plugins whose object cache is a setting. xSpeed never
	 * saves it: while it is on, the plugin writes its object-cache.php back
	 * over ours (LiteSpeed on its next settings save, W3 Total Cache on an
	 * admin page or its "remove it for me" button), so the switch waits for
	 * the administrator to turn it off there. Its other features keep
	 * running either way. (#994)
	 */
	private const FEATURE_OFF = array(
		'litespeed-cache/litespeed-cache.php' => 'litespeed',
		'w3-total-cache/w3-total-cache.php'   => 'w3tc',
	);

	/**
	 * Plugin URIs the object-cache drop-ins carry in their own header, so a
	 * leftover can be named after its plugin even when that plugin is no
	 * longer active (the plugin catalog matches page-cache headers only).
	 */
	private const KNOWN_DROPIN_URIS = array(
		'wordpress.org/plugins/redis-cache'     => 'redis-cache/redis-cache.php',
		'objectcache.pro'                       => 'object-cache-pro/object-cache-pro.php',
		'wordpress.org/plugins/wp-redis'        => 'wp-redis/wp-redis.php',
		'github.com/pantheon-systems/wp-redis'  => 'wp-redis/wp-redis.php',
		'wordpress.org/plugins/docket-cache'    => 'docket-cache/docket-cache.php',
		'docketcache.com'                       => 'docket-cache/docket-cache.php',
	);

	/** @var array|null Per-request memo of owner(). */
	private static $owner = null;

	/** @var array|null The switch whose outgoing namespace is cleared at shutdown. */
	private static $outgoing = null;

	/** @var string Redis error that stopped the last clean_source(), or ''. */
	private static $clear_error = '';

	/**
	 * Who owns wp-content/object-cache.php, and how a switch would go.
	 *
	 * @return array{
	 *   state: string,        // none|ours|foreign
	 *   label: string,        // who it belongs to, for messages
	 *   plugin: string,       // owning plugin basename, or ''
	 *   active: bool,         // owning plugin is active
	 *   strategy: string,     // one of the STRATEGY_* constants ('' unless foreign)
	 *   reason: string,       // why a refuse refuses, '' otherwise
	 *   plan: string[]        // the steps a switch will take, for the confirmation
	 * }
	 */
	public static function owner(): array {
		if ( null !== self::$owner ) {
			return self::$owner;
		}

		$path  = self::dropin_path();
		$empty = array(
			'state'    => 'none',
			'label'    => '',
			'plugin'   => '',
			'active'   => false,
			'strategy' => '',
			'reason'   => '',
			'code'     => '',
			'plan'     => array(),
		);
		if ( '' === $path || ( ! file_exists( $path ) && ! is_link( $path ) ) ) {
			return self::$owner = $empty;
		}
		if ( Object_Cache::is_our_dropin_present() ) {
			return self::$owner = array_merge( $empty, array( 'state' => 'ours' ) );
		}

		$contents = (string) @file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- read-only ownership check of a local file; an unreadable one reads as unknown.
		$plugin   = self::owner_plugin( $path, $contents );
		$label    = '' !== $plugin ? self::plugin_label( $plugin ) : self::header_label( $contents );
		$active   = '' !== $plugin && self::plugin_active( $plugin );

		$owner = array_merge(
			$empty,
			array(
				'state'  => 'foreign',
				'label'  => '' !== $label ? $label : 'object-cache.php',
				'plugin' => $plugin,
				'active' => $active,
			)
		);

		list( $owner['strategy'], $owner['reason'], $owner['code'] ) = array_pad( self::strategy( $owner ), 3, '' );
		$owner['plan'] = self::plan( $owner );

		return self::$owner = $owner;
	}

	/**
	 * Why enable or a switch would be refused before it changes anything,
	 * or null when it may go ahead. REST asks this before it saves the
	 * posted panel: a refused request must leave the settings as they were.
	 * (QA round 6 on #995)
	 *
	 * @param bool $takeover Whether the caller asked for the switch.
	 * @return array{code:string,message:string,owner:array}|null
	 */
	public static function switch_refusal( bool $takeover ): ?array {
		self::$owner = null;
		$owner       = self::owner();
		if ( 'foreign' !== $owner['state'] ) {
			return null;
		}
		if ( self::STRATEGY_REFUSE === $owner['strategy'] ) {
			return array(
				'code'    => $owner['code'],
				'message' => $owner['reason'],
				'owner'   => $owner,
			);
		}
		if ( ! $takeover ) {
			return array(
				'code'    => 'needs_takeover',
				'message' => self::refusal_message( $owner ),
				'owner'   => $owner,
			);
		}
		if ( ! self::can_manage( $owner ) ) {
			return array(
				'code'    => 'not_allowed',
				'message' => self::not_allowed_message( $owner ),
				'owner'   => $owner,
			);
		}
		return null;
	}

	/**
	 * @param array $owner Owner record.
	 */
	private static function not_allowed_message( array $owner ): string {
		/* translators: %s: plugin name. */
		return sprintf( __( 'You do not have permission to turn off %s.', 'xspeed' ), $owner['label'] );
	}

	/**
	 * Run the switch. Callers have already established that a foreign drop-in
	 * is present and that the user asked for the switch.
	 *
	 * @param array $opts Object-cache settings.
	 * @return array{ok:bool,message:string,steps:array<string,bool>,test?:array,owner:array,detect:array}
	 */
	public static function run( array $opts ): array {
		self::$owner = null;
		$owner       = self::owner();
		self::hold_back_owner_flush( (string) $owner['plugin'] );
		$steps       = array(
			'connection' => false,
			'backup'     => false,
			'owner_off'  => false,
			'leftover'   => false,
			'wp_config'  => false,
			'drop_in'    => false,
			'verified'   => false,
		);
		$fail = static function ( string $message, array $steps, array $extra = array() ) use ( $owner ): array {
			return array_merge(
				array(
					'ok'      => false,
					'message' => $message,
					'steps'   => $steps,
					'owner'   => $owner,
					'detect'  => Object_Cache::detect( true ),
				),
				$extra
			);
		};

		if ( 'foreign' !== $owner['state'] ) {
			return $fail( __( 'There is no other object cache to switch from.', 'xspeed' ), $steps, array( 'code' => 'nothing_to_switch' ) );
		}
		if ( self::STRATEGY_REFUSE === $owner['strategy'] ) {
			return $fail( $owner['reason'], $steps, array( 'code' => $owner['code'] ) );
		}
		if ( ! self::can_manage( $owner ) ) {
			return $fail( self::not_allowed_message( $owner ), $steps, array( 'code' => 'not_allowed' ) );
		}

		// A guarded plugin keeps its connection in WP_REDIS_CONFIG. Without
		// it the switch tested and installed 127.0.0.1:6379, database 0, no
		// password: "Connection refused" on most hosts. It only fills the
		// fields the site has not saved. connection() is also what the
		// confirmation and Test connection read, so the server an
		// administrator approves is the one tried here. (#936)
		$connection = self::connection( $opts );
		$imported   = $connection['imported'];
		$opts       = $connection['settings'];

		// 1. Nothing changes until the cache server answers.
		$test = Object_Cache::test_connection( $opts );
		if ( empty( $test['ok'] ) ) {
			/* translators: %s: connection error. */
			return $fail( sprintf( __( 'Could not switch: %s', 'xspeed' ), (string) $test['message'] ), $steps, array( 'test' => $test ) );
		}
		$steps['connection'] = true;

		// 2. A copy, so the original stays in place until the owner is off.
		$backup = self::backup();
		if ( '' === $backup ) {
			return $fail( __( 'Could not back up the current object-cache.php, so nothing was changed.', 'xspeed' ), $steps, array( 'test' => $test ) );
		}
		$steps['backup'] = true;

		$record = array(
			'plugin'   => $owner['plugin'],
			'label'    => $owner['label'],
			'strategy' => $owner['strategy'],
			'network'  => self::network_active( $owner['plugin'] ),
			'backup'   => $backup,
			'at'       => time(),
		);

		// The guarded plugin's own server, database and prefix, read from
		// its config alone. The clean-up, the before numbers and restore all
		// work on that, never on xSpeed's connection: in QA a saved xSpeed
		// database 9 made the clean-up delete another app's keys there while
		// the old cache in database 4 stayed, and restore then handed the
		// plugin back onto stale values. (#936)
		$source = self::is_guarded( $owner['plugin'] ) ? self::source_connection() : null;
		if ( null !== $source ) {
			$record['source'] = $source;
		}

		// Measured while the outgoing cache still serves this request, for
		// the before/after summary the panel shows once the switch is done.
		$before = null;
		if ( self::is_guarded( $owner['plugin'] ) ) {
			$before = self::measure( null !== $source ? $source['settings'] : $opts );
			// The second of two home page requests, so a page the old cache
			// had not seen yet does not count its first fill.
			Object_Cache_Probe::measure_home();
			$before['commands'] = Object_Cache_Probe::measure_home();
		}

		// 3. The owner goes first, so it cannot put its file back over ours.
		if ( ! self::owner_off( $record ) ) {
			$problem = self::rollback( $record, $steps );
			return $fail(
				'' === $problem
					/* translators: %s: plugin name. */
					? sprintf( __( 'Could not turn off %s, so nothing was changed.', 'xspeed' ), $owner['label'] )
					/* translators: %s: plugin name. */
					: sprintf( __( 'Could not turn off %s.', 'xspeed' ), $owner['label'] ) . ' ' . self::put_back_message( $record, $problem ),
				$steps,
				array( 'test' => $test )
			);
		}
		$steps['owner_off'] = true;

		// 4. Owners that do not clean up (a symlink, a plain drop-in) leave
		// their file; we hold a backup of it.
		if ( ! self::remove_foreign() ) {
			$problem = self::rollback( $record, $steps );
			return $fail(
				'' === $problem
					? __( 'Could not remove the old object-cache.php, so the switch was undone.', 'xspeed' )
					: __( 'Could not remove the old object-cache.php.', 'xspeed' ) . ' ' . self::put_back_message( $record, $problem ),
				$steps,
				array( 'test' => $test )
			);
		}
		$steps['leftover'] = true;

		// 5. Ours, through the same path a plain enable takes.
		$installed          = Object_Cache::install( $opts, $test );
		$steps['wp_config'] = ! empty( $installed['steps']['wp_config'] );
		$steps['drop_in']   = ! empty( $installed['steps']['drop_in'] );

		// 6. Ours is on disk and the owner is still off.
		$steps['verified'] = ! empty( $installed['ok'] )
			&& Object_Cache::is_our_dropin_present()
			&& self::owner_is_off( $record );

		if ( ! $steps['verified'] ) {
			$problem = self::rollback( $record, $steps );
			$why     = empty( $installed['ok'] ) ? ' ' . (string) $installed['message'] : '';
			return $fail(
				'' === $problem
					? __( 'xSpeed could not take over the object cache, so the previous setup was put back.', 'xspeed' ) . $why
					: __( 'xSpeed could not take over the object cache.', 'xspeed' ) . $why . ' ' . self::put_back_message( $record, $problem ),
				$steps,
				array( 'test' => $test )
			);
		}

		// A leftover is not offered back: its plugin is gone, and the file
		// may load code that went with it. The backup stays in uploads.
		if ( self::STRATEGY_REPLACE === $record['strategy'] ) {
			self::forget();
		} else {
			update_site_option( self::RECORD_OPTION, $record );
		}
		self::$owner = null;

		if ( null !== $before ) {
			// The fields the switch filled in are saved as the site's own, so
			// WP_REDIS_CONFIG can then be removed. Saved fields stay as saved.
			if ( array() !== $imported && class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ) {
				Settings_Manager::update( 'object-cache', $imported );
			}
			update_site_option(
				self::SUMMARY_OPTION,
				array(
					'plugin'  => $record['plugin'],
					'label'   => $record['label'],
					'prefix'  => null !== $source ? $source['prefix'] : '',
					'source'  => $source,
					'at'      => time(),
					'before'  => $before,
					'cleanup' => null,
					'warm'    => null,
				)
			);
		}

		$warm = self::queue_warmup();

		/*
		 * The previous plugin's object cache is still the one loaded in this
		 * request, and in any request already running, so options written
		 * from here on (`active_plugins` without it, first of all) land in
		 * ITS namespace. Clear that namespace once this request is done --
		 * scoped to its own keys, never its wp_cache_flush(), which empties
		 * the whole database for LiteSpeed and Redis Object Cache. Requests
		 * still in flight can write after this, so restore and Disable clear
		 * it again before the plugin is back; that one is authoritative.
		 */
		// A guarded plugin's keys are left for the clean-up the panel offers
		// next, which reports what it deleted; restore and Disable clear them
		// too before it could come back.
		if ( self::STRATEGY_REPLACE !== $record['strategy'] && ! self::is_guarded( $record['plugin'] ) ) {
			self::$outgoing = $record;
			add_action( 'shutdown', array( __CLASS__, 'clean_outgoing_namespace' ), PHP_INT_MAX );
		}

		$result = array(
			'ok'      => true,
			'message' => null !== $before
				? sprintf(
					/* translators: %s: plugin name. */
					__( 'Object caching switched from %s to xSpeed, on the same Redis server. Its Redis keys are still there. Delete them from the Object Cache screen, or with wp xspeed objcache cleanup-previous, when you are ready. Its settings stay. Its own uninstall can empty the whole Redis database, so on a database other sites or apps share, keep it installed and switched off.', 'xspeed' ),
					$owner['label']
				)
				: ( self::STRATEGY_REPLACE === $record['strategy']
				? sprintf(
					/* translators: %s: plugin name or file name. */
					__( 'Replaced the object-cache.php left by %s (a copy is in uploads/xspeed-backups/). xSpeed now handles object caching.', 'xspeed' ),
					$owner['label']
				)
				: sprintf(
					/* translators: %s: plugin name. */
					__( 'Object caching switched from %s to xSpeed. Disable can put it back.', 'xspeed' ),
					$owner['label']
				) ),
			'steps'   => $steps,
			'test'    => $test,
			'owner'   => $owner,
			'warm'    => $warm,
			'detect'  => Object_Cache::detect( true ),
		);
		if ( $warm ) {
			$result['message'] .= ' ' . sprintf(
				/* translators: %d: number of pages. */
				__( 'Up to %d of the busiest pages are being requested in the background to fill the new cache.', 'xspeed' ),
				self::WARM_LIMIT
			);
		}
		return $result;
	}

	/**
	 * Put the plugin xSpeed switched from back in charge. Runs after
	 * Object_Cache::disable() has removed our drop-in.
	 *
	 * All or nothing: when any step fails, the plugin is taken out of the
	 * picture again and the record stays, so disable() can put xSpeed back
	 * and Restore can be asked for again. A failed restore used to forget
	 * the switch and leave both caches off. (#936)
	 *
	 * @return array{ok:bool,message:string,undone:bool,pending?:bool} undone: on failure,
	 *         whether the plugin is off again and its file gone, so the
	 *         slot is free for ours. pending: a 1.4.x switch whose
	 *         plugin still has its object cache off; nothing was handed back.
	 */
	public static function restore(): array {
		$record = self::record();
		if ( null === $record ) {
			return array(
				'ok'      => false,
				'message' => __( 'There is no previous object cache to restore.', 'xspeed' ),
				'undone'  => true,
			);
		}

		$problem     = self::put_back( $record );
		self::$owner = null;
		if ( 'setting' === $problem ) {
			// Our drop-in is gone and the plugin's settings were left as they
			// are, so there is nothing to undo and nothing left to restore.
			delete_site_option( self::RECORD_OPTION );
			return array(
				'ok'      => true,
				'message' => self::put_back_message( $record, $problem ),
				'undone'  => false,
				// Not handed back: the plugin's object cache is still off.
				'pending' => true,
			);
		}
		if ( '' === $problem ) {
			delete_site_option( self::RECORD_OPTION );
			return array(
				'ok'      => true,
				/* translators: %s: plugin name. */
				'message' => sprintf( __( '%s is handling object caching again.', 'xspeed' ), $record['label'] ),
				'undone'  => false,
			);
		}

		return array(
			'ok'      => false,
			'problem' => $problem,
			'message' => self::put_back_message( $record, $problem ),
			'undone'  => self::take_back( $record ),
		);
	}

	/**
	 * What a restore that did not complete left, worded for the user.
	 *
	 * @param string $problem    put_back() problem code.
	 * @param bool   $xspeed_on  Whether xSpeed's object cache is back in place.
	 * @return string
	 */
	public static function restore_failed_message( string $problem, bool $xspeed_on ): string {
		$record = self::record();
		$label  = null !== $record ? $record['label'] : __( 'The previous plugin', 'xspeed' );
		switch ( $problem ) {
			case 'owner':
				/* translators: %s: plugin name. */
				$why = sprintf( __( '%s could not be turned back on (is it still installed?).', 'xspeed' ), $label );
				break;
			case 'file':
				/* translators: %s: plugin name. */
				$why = sprintf( __( 'The object-cache.php of %s could not be put back (is wp-content writable?).', 'xspeed' ), $label );
				break;
			case 'meta':
				$why = self::metadata_message( $label, self::metadata_check() );
				break;
			case 'stale':
			case 'stale_on':
				$why = '' !== self::$clear_error
					/* translators: 1: plugin name, 2: why Redis refused. */
					? sprintf( __( 'The values %1$s cached in Redis before the switch could not all be cleared, because %2$s.', 'xspeed' ), $label, self::refusal_reason( self::$clear_error ) )
					/* translators: %s: plugin name. */
					: sprintf( __( 'The values %s cached in Redis before the switch could not all be cleared.', 'xspeed' ), $label );
				break;
			default:
				$why = __( "xSpeed's object-cache.php could not be removed.", 'xspeed' );
		}
		if ( $xspeed_on ) {
			return $why . ' ' . sprintf(
				/* translators: %s: plugin name. */
				__( 'Restore did not go ahead. %s is off, xSpeed is running the object cache again, and the switch is kept, so you can restore again once this is fixed.', 'xspeed' ),
				$label
			);
		}
		return $why . ' ' . __( 'xSpeed could not be put back either, so WordPress is using its built-in cache. The switch is kept. Turn the object cache on again, or restore again once this is fixed.', 'xspeed' );
	}

	/**
	 * Undo a restore that stopped part way: the plugin off again, with its
	 * deactivation's file delete and flush held back as in a switch, and
	 * its drop-in out of the slot.
	 *
	 * @param array $record Switch record.
	 * @return bool Whether the plugin is off and no foreign file is left.
	 */
	private static function take_back( array $record ): bool {
		self::$owner = null;
		if ( ! self::owner_is_off( $record ) && ! self::owner_off( $record ) ) {
			return false;
		}
		$free        = self::remove_foreign();
		self::$owner = null;
		return $free && self::owner_is_off( $record );
	}

	/**
	 * The recorded switch, or null.
	 *
	 * @return array{plugin:string,label:string,strategy:string,network:bool,backup:string,at:int,source:?array}|null
	 */
	public static function record(): ?array {
		$record = get_site_option( self::RECORD_OPTION, null );
		if ( ! is_array( $record ) || empty( $record['strategy'] ) || empty( $record['label'] ) ) {
			return null;
		}
		return array(
			'plugin'   => (string) ( $record['plugin'] ?? '' ),
			'label'    => (string) $record['label'],
			'strategy' => (string) $record['strategy'],
			'network'  => ! empty( $record['network'] ),
			'backup'   => (string) ( $record['backup'] ?? '' ),
			'at'       => (int) ( $record['at'] ?? 0 ),
			'source'   => self::valid_source( $record['source'] ?? null ),
		);
	}

	/**
	 * Why enable() refused, worded for the owner it found. A leftover is not
	 * "handling" anything and there is nothing to put back later. (#687)
	 *
	 * @param array $owner owner() record.
	 * @return string
	 */
	public static function refusal_message( array $owner ): string {
		if ( self::STRATEGY_REFUSE === $owner['strategy'] ) {
			return $owner['reason'];
		}
		if ( self::STRATEGY_REPLACE === $owner['strategy'] && ! empty( $owner['active'] ) ) {
			// Active with its object cache turned off: "not active" was
			// wrong, and sent admins looking for a plugin to deactivate. (#1071)
			return sprintf(
				/* translators: %s: plugin name. */
				__( 'wp-content/object-cache.php was left by %s, whose object cache is turned off. Switch to xSpeed to replace it (a copy is kept in uploads/xspeed-backups/). Its other features keep running.', 'xspeed' ),
				$owner['label']
			);
		}
		if ( self::STRATEGY_REPLACE === $owner['strategy'] ) {
			return sprintf(
				/* translators: %s: plugin name or file name. */
				__( 'wp-content/object-cache.php was left by %s, which is not active. Switch to xSpeed to replace it (a copy is kept in uploads/xspeed-backups/).', 'xspeed' ),
				$owner['label']
			);
		}
		return sprintf(
			/* translators: %s: plugin name. */
			__( '%s handles object caching on this site. Switch to xSpeed to take it over; Disable can put it back later.', 'xspeed' ),
			$owner['label']
		);
	}

	/** Shutdown after a switch: clear the outgoing plugin's own keys. */
	public static function clean_outgoing_namespace(): void {
		if ( null !== self::$outgoing ) {
			self::clean_namespace( self::$outgoing );
			self::$outgoing = null;
		}
	}

	/** Forget the recorded switch without acting on it. */
	public static function forget(): void {
		delete_site_option( self::RECORD_OPTION );
		self::forget_summary();
	}

	/**
	 * xSpeed was disabled without putting the previous plugin back. Clear its
	 * namespace anyway, so turning it on by hand later does not start from
	 * the snapshot the switch left there, then forget the switch.
	 */
	public static function discard(): void {
		$record = self::record();
		if ( null !== $record ) {
			self::clean_namespace( $record );
		}
		self::forget();
	}

	/** Drop the per-request memo (tests, and after the file changes). */
	public static function reset(): void {
		self::$owner = null;
	}

	// ─────────────────────────── Ownership ───────────────────────────

	/**
	 * Basename of the plugin that owns the drop-in, or ''.
	 *
	 * Evidence in order of strength: a symlink into a plugin's folder, a
	 * byte-identical copy of a template an active plugin ships, the drop-in's
	 * Plugin URI matching an active plugin's, then the catalog's tokens.
	 *
	 * @param string $path     Drop-in path.
	 * @param string $contents Drop-in contents.
	 * @return string
	 */
	private static function owner_plugin( string $path, string $contents ): string {
		$plugins_dir = defined( 'WP_PLUGIN_DIR' ) ? rtrim( str_replace( '\\', '/', (string) WP_PLUGIN_DIR ), '/' ) : '';

		if ( is_link( $path ) && '' !== $plugins_dir ) {
			$target = realpath( $path );
			$target = false !== $target ? str_replace( '\\', '/', $target ) : '';
			if ( '' !== $target && 0 === strpos( $target, $plugins_dir . '/' ) ) {
				$folder = strtok( substr( $target, strlen( $plugins_dir . '/' ) ), '/' );
				$match  = self::plugin_in_folder( (string) $folder );
				if ( '' !== $match ) {
					return $match;
				}
			}
		}

		$uri  = self::header_value( $contents, 'Plugin URI' );
		$hash = '' !== $contents ? md5( $contents ) : '';
		foreach ( self::active_plugins() as $plugin ) {
			$folder = dirname( $plugin );
			if ( '.' === $folder || '' === $plugins_dir ) {
				continue;
			}
			foreach ( self::templates( $plugins_dir . '/' . $folder ) as $template ) {
				if ( '' !== $hash && md5_file( $template ) === $hash ) {
					return $plugin;
				}
			}
			if ( '' !== $uri ) {
				$main = self::header_value( (string) @file_get_contents( $plugins_dir . '/' . $plugin, false, null, 0, 8192 ), 'Plugin URI' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- reading a local plugin header.
				if ( '' !== $main && rtrim( $main, '/' ) === rtrim( $uri, '/' ) ) {
					return $plugin;
				}
			}
		}

		if ( '' !== $uri ) {
			foreach ( self::KNOWN_DROPIN_URIS as $needle => $plugin ) {
				if ( false !== stripos( $uri, $needle ) ) {
					return $plugin;
				}
			}
		}

		if ( class_exists( __NAMESPACE__ . '\\Cache_Plugin_Catalog' ) ) {
			$hit = Cache_Plugin_Catalog::identify_object_dropin( $contents );
			if ( null !== $hit && 'xspeed/xspeed.php' !== $hit ) {
				return $hit;
			}
		}
		return '';
	}

	/**
	 * Files named like an object-cache template inside a plugin folder,
	 * three levels deep at most. Only runs while a foreign drop-in exists.
	 *
	 * @param string $dir Plugin folder.
	 * @return string[]
	 */
	private static function templates( string $dir ): array {
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$found = array();
		foreach ( array( '/', '/*/', '/*/*/' ) as $depth ) {
			foreach ( (array) glob( $dir . $depth . '*object-cache*.php' ) as $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					$found[] = $file;
				}
			}
		}
		return $found;
	}

	/**
	 * Why a switch must not happen, and which way it would go otherwise.
	 *
	 * Every refusal carries a code: REST answers it as a 409 with that code,
	 * so a client can tell a refused switch from a failed one without
	 * reading the message.
	 *
	 * @param array $owner Partial owner record.
	 * @return array{0:string,1:string,2?:string} Strategy, reason and, for a refusal, its code.
	 */
	private static function strategy( array $owner ): array {
		$platform = self::platform();
		if ( '' !== $platform ) {
			return array(
				self::STRATEGY_REFUSE,
				/* translators: %s: hosting platform name. */
				sprintf( __( '%s manages the object cache on this site and would put its own back. Turn it off in your hosting dashboard if you want xSpeed to handle it.', 'xspeed' ), $platform ),
				'platform',
			);
		}

		$plugin = $owner['plugin'];
		if ( self::is_guarded( $plugin ) ) {
			// Loaded as a must-use plugin it cannot be deactivated, and it
			// would put its file back on the next request.
			if ( ! $owner['active'] && '' !== self::mu_plugin_owner( dirname( $plugin ) ) ) {
				return array(
					self::STRATEGY_REFUSE,
					sprintf(
						/* translators: %s: plugin name. */
						__( '%s is installed as a must-use plugin, so it cannot be turned off from here and would put its object-cache.php back. Remove it from wp-content/mu-plugins (or ask your host), then switch.', 'xspeed' ),
						$owner['label']
					),
					'must_use',
				);
			}
			$refusal = Redis_Config_Import::refusal();
			if ( '' !== $refusal ) {
				return array( self::STRATEGY_REFUSE, $refusal, 'unsupported_config' );
			}
			if ( $owner['active'] ) {
				return array( self::STRATEGY_DEACTIVATE, '' );
			}
		}
		if ( '' !== $plugin && $owner['active'] ) {
			if ( isset( self::OBJECT_CACHE_ONLY[ $plugin ] ) ) {
				return array( self::STRATEGY_DEACTIVATE, '' );
			}
			if ( isset( self::FEATURE_OFF[ $plugin ] ) ) {
				// Its object cache is off and the file is one it left: nobody
				// will write it back, so it is replaced like any leftover.
				if ( self::adapter_available( self::FEATURE_OFF[ $plugin ] ) && ! self::adapter_enabled( self::FEATURE_OFF[ $plugin ] ) ) {
					return array( self::STRATEGY_REPLACE, '' );
				}
				return array(
					self::STRATEGY_REFUSE,
					sprintf(
						/* translators: 1: plugin name, 2: where its object cache setting is. */
						__( 'Turn off Object Cache in %1$s (%2$s) first, then enable it here. xSpeed does not change another plugin\'s settings, and %1$s would put its object-cache.php back while its object cache is on. Its page cache and other features keep running.', 'xspeed' ),
						$owner['label'],
						self::feature_setting_location( self::FEATURE_OFF[ $plugin ] )
					),
					'feature_on',
				);
			}
			return array(
				self::STRATEGY_REFUSE,
				/* translators: %s: plugin name. */
				sprintf( __( 'Turn off the object cache in %s first, then enable it here.', 'xspeed' ), $owner['label'] ),
				'owner_active',
			);
		}

		if ( '' === $plugin ) {
			$mu = self::mu_plugin_owner();
			if ( '' !== $mu ) {
				return array(
					self::STRATEGY_REFUSE,
					/* translators: %s: must-use plugin file name. */
					sprintf( __( 'The must-use plugin %s manages object-cache.php and would put it back. Ask your host before switching.', 'xspeed' ), $mu ),
					'mu_plugin',
				);
			}
		}

		// Owned by nobody active: a file left behind by a plugin that is gone
		// or switched off.
		return array( self::STRATEGY_REPLACE, '' );
	}

	/**
	 * The steps a switch will take, worded for the confirmation.
	 *
	 * @param array $owner Owner record.
	 * @return string[]
	 */
	private static function plan( array $owner ): array {
		if ( self::STRATEGY_REFUSE === $owner['strategy'] ) {
			return array();
		}
		$plan   = array();
		$import = Redis_Config_Import::current();
		if ( null !== $import && array() === $import['blockers'] ) {
			$from = 'env' === $import['from'] ? Redis_Config_Import::ENV : Redis_Config_Import::CONSTANT;
			if ( ! self::may_read_server() ) {
				// The plan reaches a site administrator of a network through
				// /object-cache/detect. The shared server's host, port,
				// database and prefix are hidden from them everywhere else
				// in the panel, so the plan does not name them either. (#1130)
				/* translators: %s: WP_REDIS_CONFIG or OBJECTCACHE_CONFIG. */
				$plan[] = sprintf( __( 'Connect to the network\'s Redis server with the connection from %s.', 'xspeed' ), $from );
				return array_merge( $plan, self::plan_steps( $owner ) );
			}
			// What connection() resolves, which is what run() connects to.
			$connection = self::connection();
			$step       = sprintf(
				/* translators: 1: Redis server (host:port or socket path), 2: database number, 3: key prefix. */
				__( 'Connect to Redis at %1$s, database %2$d, and keep xSpeed\'s keys under %3$s.', 'xspeed' ),
				$connection['server'],
				$connection['database'],
				$connection['key_prefix']
			);
			$taken      = array_diff( array_keys( $connection['imported'] ), array( 'backend' ) );
			if ( array() !== $taken ) {
				/* translators: %s: WP_REDIS_CONFIG or OBJECTCACHE_CONFIG. */
				$step .= ' ' . sprintf( __( 'Fields you never saved come from %s.', 'xspeed' ), $from );
			}
			if ( array() !== $connection['saved_wins'] ) {
				/* translators: %s: WP_REDIS_CONFIG or OBJECTCACHE_CONFIG. */
				$step .= ' ' . sprintf( __( 'Your saved fields are used instead of %s where both are set.', 'xspeed' ), $from );
			}
			$plan[] = $step;
		}
		return array_merge( $plan, self::plan_steps( $owner ) );
	}

	/**
	 * Whether the user asking may read the cache server's address. A site
	 * administrator of a network may not: the server is the network's.
	 */
	private static function may_read_server(): bool {
		$module = '\\XSpeed\\Modules\\ObjectCache\\ObjectCacheModule';
		return ! class_exists( $module ) || $module::may_change_network_settings();
	}

	/**
	 * The plan's steps after the connection step.
	 *
	 * @param array $owner Owner record.
	 * @return string[]
	 */
	private static function plan_steps( array $owner ): array {
		$plan   = array();
		$plan[] = __( 'Test the connection to your cache server. Nothing changes if it fails.', 'xspeed' );
		$plan[] = __( 'Back up the current object-cache.php to wp-content/uploads/xspeed-backups/.', 'xspeed' );
		if ( self::STRATEGY_DEACTIVATE === $owner['strategy'] && self::is_guarded( $owner['plugin'] ) ) {
			/* translators: %s: plugin name. */
			$plan[] = sprintf( __( 'Deactivate %s without letting it empty the Redis database or delete its object-cache.php, then remove that file (the backup keeps a copy).', 'xspeed' ), $owner['label'] );
		} elseif ( self::STRATEGY_DEACTIVATE === $owner['strategy'] ) {
			/* translators: %s: plugin name. */
			$plan[] = sprintf( __( 'Deactivate %s. It removes its own object-cache.php as it goes.', 'xspeed' ), $owner['label'] );
		} elseif ( ! empty( $owner['active'] ) ) {
			/* translators: %s: plugin name. */
			$plan[] = sprintf( __( 'Remove the object-cache.php left by %s, whose object cache is turned off.', 'xspeed' ), $owner['label'] );
		} else {
			/* translators: %s: plugin name or file name. */
			$plan[] = sprintf( __( 'Remove the object-cache.php left by %s, which is not active.', 'xspeed' ), $owner['label'] );
		}
		$plan[] = __( "Install xSpeed's object cache and check it is in place.", 'xspeed' );
		$plan[] = __( 'If any step fails, put everything back as it was.', 'xspeed' );
		return $plan;
	}

	/**
	 * host:port, or the socket path, for the plan. Never a credential.
	 *
	 * @param array $settings Mapped settings.
	 * @return string
	 */
	private static function server_label( array $settings ): string {
		// The label is printed by REST, the CLI and the panel. (#1065)
		// Sentinel names its primary at connect time, so the label says
		// where it is asked, not the unused host field. (#1130)
		if ( 'sentinel' === ( $settings['redis_topology'] ?? '' ) ) {
			$nodes = array();
			foreach ( Redis_Topology::parse_servers( (string) ( $settings['redis_servers'] ?? '' ), 26379 ) as $node ) {
				$nodes[] = $node['host'] . ':' . $node['port'];
			}
			return sprintf( 'sentinel %s (%s)', (string) ( $settings['redis_sentinel_service'] ?? 'mymaster' ), implode( ', ', $nodes ) );
		}
		$host = Object_Cache::without_userinfo( (string) ( $settings['redis_host'] ?? '127.0.0.1' ) );
		if ( '/' === substr( $host, 0, 1 ) || 0 === stripos( $host, 'unix:' ) ) {
			return $host;
		}
		return $host . ':' . (int) ( $settings['redis_port'] ?? 6379 );
	}

	/**
	 * A hosting platform that ships its own object cache, or ''.
	 *
	 * @return string
	 */
	private static function platform(): string {
		if ( defined( 'WPE_APIKEY' ) || class_exists( 'WpeCommon' ) ) {
			return 'WP Engine';
		}
		if ( ( defined( 'IS_ATOMIC' ) && constant( 'IS_ATOMIC' ) ) || defined( 'WPCOMSH_VERSION' ) ) {
			return 'WordPress.com';
		}
		if ( defined( 'IS_PRESSABLE' ) && constant( 'IS_PRESSABLE' ) ) {
			return 'Pressable';
		}
		if ( defined( 'PANTHEON_ENVIRONMENT' ) || false !== getenv( 'PANTHEON_ENVIRONMENT' ) ) {
			return 'Pantheon';
		}
		return '';
	}

	/**
	 * A must-use plugin that mentions object-cache.php, or ''. Hosts install
	 * their object cache that way; deactivating one is not possible.
	 *
	 * @return string
	 */
	private static function mu_plugin_owner( string $needle = 'object-cache.php' ): string {
		$dir = defined( 'WPMU_PLUGIN_DIR' ) ? (string) WPMU_PLUGIN_DIR : '';
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return '';
		}
		// A plugin folder copied into mu-plugins is loaded by a one-line
		// loader file, which is the file that names it.
		foreach ( (array) glob( $dir . '/*.php' ) as $file ) {
			if ( ! is_string( $file ) || filesize( $file ) > 512000 ) {
				continue;
			}
			$code = (string) @file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- reading a local mu-plugin.
			if ( false !== strpos( $code, $needle ) ) {
				return basename( $file );
			}
		}
		return '';
	}

	// ─────────────────────── Guarded plugins (#936) ───────────────────────

	/**
	 * @param string $plugin Plugin basename.
	 * @return bool
	 */
	public static function is_guarded( string $plugin ): bool {
		return isset( self::GUARDED_DEACTIVATE[ $plugin ] );
	}

	/**
	 * The object-cache settings WP_REDIS_CONFIG maps to, for the fields the
	 * site has not saved and no wp-config.php constant pins. A saved field
	 * is the admin's choice (a socket, their own prefix) and always wins;
	 * the settings filter in ObjectCacheModule applies the same rule, so
	 * Test connection and the switch connect to the same server.
	 *
	 * @param array $opts Current settings.
	 * @return array<string,mixed>
	 */
	private static function imported_settings( array $opts ): array {
		$import = Redis_Config_Import::current();
		if ( null === $import || array() !== $import['blockers'] ) {
			return array();
		}
		$stored = class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ? get_option( Settings_Manager::OPTION_PREFIX . 'object-cache', array() ) : array();
		$stored = is_array( $stored ) ? $stored : array();
		$out        = array();
		$login_wins = self::config_login_wins();
		foreach ( $import['settings'] as $key => $value ) {
			if ( array_key_exists( $key, $stored ) && ! ( $login_wins && in_array( $key, self::LOGIN_FIELDS, true ) ) ) {
				continue;
			}
			if ( class_exists( __NAMESPACE__ . '\\Settings_Manager' ) && null !== Settings_Manager::foreign_constant( 'object-cache', $key ) ) {
				continue;
			}
			if ( array_key_exists( $key, $opts ) || 'backend' === $key ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/** Fields that make up the Redis login. */
	private const LOGIN_FIELDS = array( 'redis_user', 'redis_password' );

	/**
	 * Whether WP_REDIS_CONFIG's login beats a saved one: while a guarded
	 * plugin is active and its object-cache.php is in the slot, it logs in
	 * with that config on every request, so the config is the login known
	 * to work. A saved login is then left from an earlier time xSpeed ran
	 * the cache; after a rotation it fails, or logs in as another user. A
	 * saved host, socket or prefix is still the admin's choice. (#1130)
	 *
	 * Reads the plugin list and the slot directly, not owner(), which
	 * builds its plan from connection() and would come back here.
	 *
	 * @return bool
	 */
	private static function config_login_wins(): bool {
		if ( Object_Cache::is_our_dropin_present() || ! file_exists( self::dropin_path() ) ) {
			return false;
		}
		foreach ( array_keys( self::GUARDED_DEACTIVATE ) as $plugin ) {
			if ( self::plugin_active( $plugin ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Which object-cache setting each WP_REDIS_CONFIG key feeds, to tell
	 * the keys a switch carries over from the ones a saved field replaces.
	 */
	private const CONFIG_FIELDS = array(
		'url'          => array( 'redis_host', 'redis_port', 'redis_database', 'redis_user', 'redis_password' ),
		'scheme'       => array( 'redis_host' ),
		'host'         => array( 'redis_host' ),
		'path'         => array( 'redis_host' ),
		'socket'       => array( 'redis_host' ),
		'port'         => array( 'redis_port' ),
		'database'     => array( 'redis_database' ),
		'username'     => array( 'redis_user' ),
		'password'     => array( 'redis_password' ),
		'timeout'      => array( 'connection_timeout' ),
		'read_timeout' => array( 'read_timeout' ),
		'persistent'   => array( 'persistent' ),
		'prefix'       => array( 'key_prefix' ),
		'maxttl'       => array( 'maxttl' ),
		'serializer'   => array( 'serializer' ),
	);

	/**
	 * The Redis server, database and key prefix a switch uses, and which of
	 * them come from WP_REDIS_CONFIG. The one place this is worked out: the
	 * switch, its confirmation, the WP_REDIS_CONFIG card in the panel and
	 * `wp xspeed objcache status` all read it, and Test connection starts
	 * from the same settings. A field the site saved wins; an imported value
	 * only fills a field it never saved. Found in QA: the confirmation named
	 * the imported TCP server and prefix while the switch used a saved
	 * socket and prefix. (#936)
	 *
	 * @param array|null $opts Settings to start from; null reads the saved ones.
	 * @return array{
	 *   settings: array<string,mixed>,
	 *   imported: array<string,mixed>,
	 *   saved_wins: string[],
	 *   server: string,
	 *   database: int,
	 *   key_prefix: string
	 * } `imported` holds the values taken from the config; `saved_wins` the
	 *   fields whose saved value is used instead of the config's.
	 */
	public static function connection( ?array $opts = null ): array {
		if ( null === $opts ) {
			$opts = self::saved_settings();
		}
		$imported = self::imported_settings( $opts );
		$settings = array_merge( $opts, $imported );

		$saved_wins = array();
		$import     = Redis_Config_Import::current();
		if ( null !== $import && array() === $import['blockers'] ) {
			foreach ( $import['settings'] as $key => $value ) {
				if ( 'backend' === $key || array_key_exists( $key, $imported ) || ! array_key_exists( $key, $settings ) ) {
					continue;
				}
				if ( (string) $settings[ $key ] !== (string) $value ) {
					$saved_wins[] = (string) $key;
				}
			}
		}

		$prefix = (string) ( $settings['key_prefix'] ?? '' );
		if ( '' === $prefix ) {
			$prefix = Object_Cache::effective_salt( $settings );
		}

		return array(
			'settings'   => $settings,
			'imported'   => $imported,
			'saved_wins' => $saved_wins,
			'server'     => self::server_label( $settings ),
			'database'   => (int) ( $settings['redis_database'] ?? 0 ),
			'key_prefix' => $prefix,
		);
	}

	/**
	 * The WP_REDIS_CONFIG summary for the panel and CLI, told apart by what
	 * the switch will really do: `carried` lists only the keys whose value
	 * is used, `saved_wins` the keys a saved field replaces, and
	 * `key_prefix` the prefix xSpeed's keys will have. Key names and the
	 * prefix only; never a password or the licence token.
	 *
	 * @return array{from:string,carried:string[],not_carried:string[],saved_wins:string[],blockers:string[],prefix:string,key_prefix:string,server:string,database:int}|null
	 */
	public static function config_summary(): ?array {
		$summary = Redis_Config_Import::summary();
		if ( null === $summary ) {
			return null;
		}
		$summary['saved_wins'] = array();
		$summary['key_prefix'] = '';
		$summary['server']     = '';
		$summary['database']   = 0;
		if ( array() !== $summary['blockers'] ) {
			return $summary;
		}
		$connection = self::connection();
		$import     = Redis_Config_Import::current();
		$offered    = null !== $import ? array_keys( $import['settings'] ) : array();
		$carried    = array();
		foreach ( $summary['carried'] as $key ) {
			$fields = array_values( array_intersect( self::CONFIG_FIELDS[ $key ] ?? array(), $offered ) );
			// A key is replaced only when every field it feeds is.
			if ( array() !== $fields && array() === array_diff( $fields, $connection['saved_wins'] ) ) {
				$summary['saved_wins'][] = $key;
				continue;
			}
			$carried[] = $key;
		}
		$summary['carried']    = $carried;
		$summary['key_prefix'] = $connection['key_prefix'];
		$summary['server']     = $connection['server'];
		$summary['database']   = $connection['database'];
		return $summary;
	}

	/**
	 * The saved object-cache settings, or the defaults of the connection
	 * fields before the settings layer is up.
	 *
	 * @return array<string,mixed>
	 */
	private static function saved_settings(): array {
		$settings = class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ? (array) Settings_Manager::get( 'object-cache' ) : array();
		if ( array() !== $settings ) {
			return $settings;
		}
		$stored = get_option( 'xspeed_module_object-cache', array() );
		return array_merge(
			array(
				'backend'            => 'redis',
				'redis_host'         => '127.0.0.1',
				'redis_port'         => 6379,
				'redis_user'         => '',
				'redis_password'     => '',
				'redis_database'     => 0,
				'key_prefix'         => '',
				'connection_timeout' => 1,
				'persistent'         => false,
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * The guarded plugin's own Redis server, database and key prefix, from
	 * its config alone: WP_REDIS_CONFIG, or the environment it is built
	 * from. Never xSpeed's saved fields, which may name another database or
	 * socket. The defaults are the ones a Redis client uses when the config
	 * leaves a field out. Null when there is no config, or one the switch
	 * refuses (a cluster).
	 *
	 * @return array{settings:array<string,mixed>,server:string,database:int,prefix:string}|null
	 */
	public static function source_connection(): ?array {
		$import = Redis_Config_Import::current();
		if ( null === $import || array() !== $import['blockers'] ) {
			return null;
		}
		$settings = array_merge(
			array(
				'backend'            => 'redis',
				'redis_host'         => '127.0.0.1',
				'redis_port'         => 6379,
				'redis_user'         => '',
				'redis_password'     => '',
				'redis_database'     => 0,
				'connection_timeout' => 1,
			),
			$import['settings']
		);
		// Its prefix is matched on its own below; the mapped key_prefix is
		// the one xSpeed would use, and a persistent socket is not wanted
		// for a one-off sweep.
		$settings['key_prefix'] = '';
		$settings['persistent'] = false;
		return array(
			'settings' => $settings,
			'server'   => self::server_label( $settings ),
			'database' => (int) $settings['redis_database'],
			'prefix'   => (string) $import['prefix'],
		);
	}

	/**
	 * A stored source connection, or null when it is missing or malformed
	 * (a switch made before the source was recorded).
	 *
	 * @param mixed $source Stored value.
	 * @return array{settings:array<string,mixed>,server:string,database:int,prefix:string}|null
	 */
	private static function valid_source( $source ): ?array {
		if ( ! is_array( $source ) || ! is_array( $source['settings'] ?? null ) || '' === (string) ( $source['settings']['redis_host'] ?? '' ) ) {
			return null;
		}
		return array(
			'settings' => $source['settings'],
			'server'   => (string) ( $source['server'] ?? self::server_label( $source['settings'] ) ),
			'database' => (int) ( $source['database'] ?? ( $source['settings']['redis_database'] ?? 0 ) ),
			'prefix'   => (string) ( $source['prefix'] ?? '' ),
		);
	}

	/**
	 * Whether two source connections name the same keys: server, database
	 * and prefix.
	 *
	 * @param array $a Source connection.
	 * @param array $b Source connection.
	 * @return bool
	 */
	private static function same_source( array $a, array $b ): bool {
		return $a['server'] === $b['server'] && $a['database'] === $b['database'] && $a['prefix'] === $b['prefix'];
	}

	/**
	 * Where the guarded plugin keeps its keys, for the clean-up: what was
	 * recorded at the switch, checked against its config now.
	 *
	 * @param array $summary The switch summary.
	 * @return array{source:?array,error:string,code:string}
	 */
	private static function cleanup_source( array $summary ): array {
		$label  = (string) ( $summary['label'] ?? '' );
		$source = self::valid_source( $summary['source'] ?? null );
		if ( null === $source ) {
			return array(
				'source' => null,
				'code'   => 'source_unknown',
				'error'  => sprintf(
					/* translators: %s: plugin name. */
					__( 'xSpeed did not record which Redis server and database %s used when it switched, so it cannot tell its keys apart and deleted nothing.', 'xspeed' ),
					$label
				),
			);
		}
		$live = self::source_connection();
		if ( null !== $live && ! self::same_source( $live, $source ) ) {
			return array(
				'source' => null,
				'code'   => 'source_ambiguous',
				'error'  => sprintf(
					/* translators: 1: plugin name, 2: server, 3: database number, 4: key prefix, 5: server, 6: database number, 7: key prefix. */
					__( '%1$s used Redis at %2$s, database %3$d, prefix "%4$s" when xSpeed switched, but WP_REDIS_CONFIG now names %5$s, database %6$d, prefix "%7$s". xSpeed cannot tell which one holds its old keys, so it deleted nothing.', 'xspeed' ),
					$label,
					$source['server'],
					$source['database'],
					$source['prefix'],
					$live['server'],
					$live['database'],
					$live['prefix']
				),
			);
		}
		return array(
			'source' => $source,
			'code'   => '',
			'error'  => '',
		);
	}

	/**
	 * Why Disable cannot put the guarded plugin back, or ''. Checked before
	 * anything is removed, so a restore that cannot clear the plugin's old
	 * keys changes nothing. It reads the plugin's config as it is now, since
	 * that is where the plugin will connect when it is back.
	 *
	 * @return string
	 */
	public static function restore_blocker(): string {
		$record = self::record();
		if ( null === $record || ! self::is_guarded( $record['plugin'] ) ) {
			return '';
		}
		$label = $record['label'];
		$live  = self::source_connection();
		if ( null === $live ) {
			return sprintf(
				/* translators: %s: plugin name. */
				__( '%s reads its Redis connection from WP_REDIS_CONFIG in wp-config.php, and there is no usable one now, so it was not put back and nothing was changed. Add WP_REDIS_CONFIG back, then disable again with restore.', 'xspeed' ),
				$label
			);
		}
		// Every place the clear will sweep, and every command it will send
		// there. Reaching Redis is not enough: an ACL user that may not
		// SCAN or delete, or a read-only replica, would let the clear fail
		// after our drop-in is gone. A SCAN step and an UNLINK of a key that
		// does not exist change nothing and get the same error the clear
		// would. (#936)
		foreach ( self::source_targets( $record ) as $target ) {
			if ( '' === $target['prefix'] ) {
				return sprintf(
					/* translators: 1: plugin name, 2: database number. */
					__( '%1$s uses no key prefix, so xSpeed cannot tell its keys in Redis database %2$d from other keys and clear the values it cached before the switch. It was not put back and nothing was changed. Disable without restore. Turn it on yourself only if nothing else uses Redis database %2$d, since its flush empties the whole database.', 'xspeed' ),
					$label,
					$target['database']
				);
			}
			$client = Object_Cache::open_redis( $target['settings'] );
			if ( null === $client ) {
				return sprintf(
					/* translators: 1: plugin name, 2: server, 3: database number. */
					__( 'Could not reach Redis at %2$s, database %3$d, where %1$s keeps its cache. Its old values there could not be cleared, so it was not put back and nothing was changed.', 'xspeed' ),
					$label,
					$target['server'],
					$target['database']
				);
			}
			$probe = $target['prefix'] . ':xspeed-restore-probe';
			$error = '';
			if ( false === $client->scan_step( '0', self::glob_escape( $probe ), 1 ) ) {
				$error = '' !== $client->last_error() ? $client->last_error() : 'dropped';
			} elseif ( ! is_int( $client->unlink( array( $probe ) ) ) ) {
				$error = '' !== $client->last_error() ? $client->last_error() : 'dropped';
			}
			$client->close();
			if ( '' !== $error ) {
				return sprintf(
					/* translators: 1: plugin name, 2: server, 3: database number, 4: why Redis refused. */
					__( 'Redis at %2$s, database %3$d, where %1$s keeps its cache, would not let xSpeed find and delete its old values, because %4$s. It was not put back and nothing was changed.', 'xspeed' ),
					$label,
					$target['server'],
					$target['database'],
					self::refusal_reason( $error )
				);
			}
		}
		$meta = self::metadata_check();
		if ( '' !== $meta ) {
			return self::metadata_message( $label, $meta );
		}
		return '';
	}

	/**
	 * Whether the guarded plugin's metadata key is still in Redis where its
	 * config points now, and still describes that config.
	 *
	 * Without that key the plugin treats the whole database as suspect on
	 * its first load and runs FLUSHDB, which deletes every other app's keys
	 * in a shared database. The key can go while xSpeed runs the cache: an
	 * LRU eviction on a full Redis, a restart without persistence, a manual
	 * delete, or a WP_REDIS_CONFIG now naming another prefix or database.
	 * The plugin flushes the same way when the key no longer matches: a
	 * WordPress update since the switch (minor updates are automatic), or a
	 * changed serializer, compression, split_alloptions or client. Handing
	 * back is refused then; the key's contents are the plugin's own, so
	 * xSpeed cannot write it back. (#1130)
	 *
	 * @return string '' when the key is there and matches; 'missing',
	 *                'unreadable', 'changed:<field>', or the Redis error.
	 */
	public static function metadata_check(): string {
		$live = self::source_connection();
		if ( null === $live || '' === $live['prefix'] ) {
			// restore_blocker() refuses these cases with its own message.
			return '';
		}
		$client = Object_Cache::open_redis( $live['settings'] );
		if ( null === $client ) {
			return 'unreachable';
		}
		$raw   = $client->get( $live['prefix'] . ':' . self::SPARED_KEYS[0] );
		$error = $client->last_error();
		$client->close();
		if ( false === $raw ) {
			return '' !== $error ? $error : 'missing';
		}
		if ( ! self::strict_mode() ) {
			// Out of strict mode the plugin logs a changed config and flushes nothing.
			return '';
		}
		$meta = json_decode( (string) $raw, true );
		if ( ! is_array( $meta ) || ! is_array( $meta['config'] ?? null ) ) {
			return 'unreadable';
		}
		$changed = self::metadata_mismatch( $meta, $live['prefix'] );
		return '' === $changed ? '' : 'changed:' . $changed;
	}

	/**
	 * The first field of the stored metadata that differs from what the
	 * plugin would record now, or ''.
	 *
	 * @param array  $meta   Decoded metadata key.
	 * @param string $prefix Normalised prefix.
	 * @return string database|prefix|split_alloptions|serializer|compression|client|wordpress, or ''.
	 */
	private static function metadata_mismatch( array $meta, string $prefix ): string {
		$read   = Redis_Config_Import::read();
		$config = null !== $read ? $read['config'] : array();
		$stored = $meta['config'];
		$now    = array(
			'database'         => (int) ( $config['database'] ?? 0 ),
			'prefix'           => $prefix,
			'split_alloptions' => self::truthy( $config['split_alloptions'] ?? false ),
			'serializer'       => strtolower( (string) ( $config['serializer'] ?? 'php' ) ),
			'compression'      => strtolower( (string) ( $config['compression'] ?? 'none' ) ),
		);
		foreach ( $now as $field => $value ) {
			if ( ! array_key_exists( $field, $stored ) ) {
				return $field;
			}
			$was = $stored[ $field ];
			if ( 'database' === $field ) {
				$same = is_numeric( $was ) && (int) $was === $value;
			} elseif ( 'split_alloptions' === $field ) {
				$same = self::truthy( $was ) === $value;
			} else {
				$same = strtolower( (string) $was ) === $value;
			}
			if ( ! $same ) {
				return $field;
			}
		}
		$client = strtolower( (string) preg_replace( '/[^A-Za-z]/', '', (string) ( $config['client'] ?? 'phpredis' ) ) );
		if ( ! array_key_exists( 'client', $stored ) || strtolower( (string) preg_replace( '/[^A-Za-z]/', '', (string) $stored['client'] ) ) !== $client ) {
			return 'client';
		}
		global $wp_version;
		$version = is_array( $meta['versions'] ?? null ) ? (string) ( $meta['versions']['wordpress'] ?? '0' ) : '0';
		if ( is_string( $wp_version ) && '' !== $wp_version && 0 !== version_compare( $wp_version, $version ) ) {
			return 'wordpress';
		}
		return '';
	}

	/** Whether the plugin runs in strict mode, which flushes on a mismatch. On unless set off. */
	private static function strict_mode(): bool {
		$env = getenv( 'OBJECTCACHE_STRICT' );
		if ( is_string( $env ) && '' !== $env ) {
			return self::truthy( $env );
		}
		$read = Redis_Config_Import::read();
		if ( null !== $read && array_key_exists( 'strict', $read['config'] ) ) {
			return self::truthy( $read['config']['strict'] );
		}
		return true;
	}

	/** @param mixed $value Config value such as true, 1, '1', 'true', 'on' or 'yes'. */
	private static function truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'on', 'yes' ), true );
	}

	/**
	 * The refusal for a metadata key that is missing, out of date or cannot
	 * be read. Every surface (dialog, REST, WP-CLI, MCP) shows this text.
	 *
	 * @param string $label Plugin name.
	 * @param string $check metadata_check() result.
	 * @return string
	 */
	private static function metadata_message( string $label, string $check ): string {
		$live = self::source_connection();
		$key  = null !== $live ? $live['prefix'] . ':' . self::SPARED_KEYS[0] : self::SPARED_KEYS[0];
		$db   = null !== $live ? $live['database'] : 0;
		if ( 0 === strpos( $check, 'changed:' ) || 'unreadable' === $check ) {
			$field = 'unreadable' === $check ? '' : substr( $check, strlen( 'changed:' ) );
			$what  = 'wordpress' === $field
				/* translators: %s: plugin name. */
				? sprintf( __( 'WordPress was updated since %s last ran', 'xspeed' ), $label )
				: ( '' === $field
					? __( 'its contents cannot be read', 'xspeed' )
					/* translators: %s: a WP_REDIS_CONFIG field such as serializer or compression. */
					: sprintf( __( 'its %s setting is not the one in WP_REDIS_CONFIG now', 'xspeed' ), $field ) );
			return sprintf(
				/* translators: 1: plugin name, 2: Redis key name, 3: database number, 4: what changed. */
				__( 'The metadata key %2$s of %1$s no longer matches: %4$s. %1$s then empties the whole Redis database %3$d on its first load, deleting the keys of every other site or app that shares it. It was not put back and nothing was changed: xSpeed is still running the object cache. If nothing else uses database %3$d, disable without restore and turn %1$s on yourself; otherwise give %1$s a database of its own first.', 'xspeed' ),
				$label,
				$key,
				$db,
				$what
			);
		}
		if ( 'missing' !== $check ) {
			return sprintf(
				/* translators: 1: plugin name, 2: Redis key name, 3: database number. */
				__( 'xSpeed could not check that the metadata key %2$s of %1$s is still in Redis database %3$d. Without it, %1$s empties the whole database on its first load. It was not put back and nothing was changed.', 'xspeed' ),
				$label,
				$key,
				$db
			);
		}
		return sprintf(
			/* translators: 1: plugin name, 2: Redis key name, 3: database number. */
			__( 'The metadata key %2$s of %1$s is no longer in Redis database %3$d (evicted when Redis was full, lost in a restart, deleted, or WP_REDIS_CONFIG now names another prefix or database). Without it, %1$s empties the whole database on its first load, deleting the keys of every other site or app that shares it. It was not put back and nothing was changed: xSpeed is still running the object cache. If nothing else uses database %3$d, disable without restore and turn %1$s on yourself; otherwise give %1$s a database of its own first.', 'xspeed' ),
			$label,
			$key,
			$db
		);
	}

	/**
	 * Clear the guarded plugin's old values while xSpeed still runs the
	 * object cache, so a clear that fails part way, past what
	 * restore_blocker() can check, stops the restore before anything of
	 * xSpeed's is removed. Nothing writes to that namespace now: the
	 * plugin is off, and xSpeed's own keys are left by the sweep.
	 *
	 * @return string Why the restore cannot go ahead, or ''.
	 */
	public static function clear_before_restore(): string {
		$record = self::record();
		if ( null === $record || ! self::is_guarded( $record['plugin'] ) ) {
			return '';
		}
		if ( self::clean_namespace( $record ) >= 0 ) {
			return '';
		}
		$why = '' !== self::$clear_error
			/* translators: 1: plugin name, 2: why Redis refused. */
			? sprintf( __( 'The values %1$s cached in Redis before the switch could not all be cleared, because %2$s.', 'xspeed' ), $record['label'], self::refusal_reason( self::$clear_error ) )
			/* translators: %s: plugin name. */
			: sprintf( __( 'The values %s cached in Redis before the switch could not all be cleared in time.', 'xspeed' ), $record['label'] );
		return $why . ' ' . __( 'It was not put back, and xSpeed is still running the object cache.', 'xspeed' );
	}

	/**
	 * Delete the guarded plugin's keys wherever it keeps them: under its
	 * config as it is now, and where the switch recorded it if that
	 * differs. Its metadata key stays (see SPARED_KEYS).
	 *
	 * @param array $record Switch record.
	 * @return int Keys deleted, or -1 when a place could not be reached or
	 *             there is no prefix to match by.
	 */
	private static function clean_source( array $record ): int {
		self::$clear_error = '';
		$targets           = self::source_targets( $record );
		if ( array() === $targets ) {
			return -1;
		}
		$total = 0;
		foreach ( $targets as $target ) {
			// Only by its prefix: without one its keys cannot be told apart
			// from anyone else's, and nothing here may empty the database.
			if ( '' === $target['prefix'] ) {
				return -1;
			}
			$swept = self::sweep_keys( $target['settings'], $target['prefix'], 5.0, self::xspeed_salt( $target ) );
			if ( '' !== $swept['error'] || ! $swept['done'] ) {
				self::$clear_error = $swept['error'];
				return -1;
			}
			$total += $swept['deleted'];
		}
		return $total;
	}

	/**
	 * Where the guarded plugin keeps its keys: its config as it is now,
	 * and where the switch recorded it if that differs.
	 *
	 * @param array $record Switch record.
	 * @return array[] Source connections.
	 */
	private static function source_targets( array $record ): array {
		$targets = array();
		$live    = self::source_connection();
		if ( null !== $live ) {
			$targets[] = $live;
		}
		$recorded = self::valid_source( $record['source'] ?? null );
		if ( null === $recorded ) {
			$summary  = get_site_option( self::SUMMARY_OPTION, null );
			$recorded = is_array( $summary ) ? self::valid_source( $summary['source'] ?? null ) : null;
		}
		if ( null !== $recorded && ( null === $live || ! self::same_source( $live, $recorded ) ) ) {
			$targets[] = $recorded;
		}
		return $targets;
	}

	/**
	 * The prefix of xSpeed's own keys when they may share the old plugin's
	 * database, so its sweep leaves them; '' when xSpeed uses another
	 * database number, where nothing under the old prefix is ours. The
	 * server is not compared: localhost and 127.0.0.1 are one server.
	 *
	 * @param array $source Source connection.
	 * @return string
	 */
	private static function xspeed_salt( array $source ): string {
		$opts = class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ? (array) Settings_Manager::get( 'object-cache' ) : array();
		if ( (int) ( $opts['redis_database'] ?? 0 ) !== $source['database'] ) {
			return '';
		}
		return Object_Cache::effective_salt( $opts );
	}

	/**
	 * Whether the plugin is in the active list as stored in the database,
	 * read past every object cache. A stale cached copy is what made a
	 * restored plugin read itself as inactive. (#936)
	 *
	 * @param array $record Switch record.
	 * @return bool
	 */
	private static function active_in_database( array $record ): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return self::plugin_active( $record['plugin'] );
		}
		if ( ! empty( $record['network'] ) && function_exists( 'is_multisite' ) && is_multisite() ) {
			$raw  = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s LIMIT 1", 'active_sitewide_plugins' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the point is to read past the object cache.
			$list = maybe_unserialize( (string) $raw );
			return is_array( $list ) && isset( $list[ $record['plugin'] ] );
		}
		$raw  = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'active_plugins' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the point is to read past the object cache.
		$list = maybe_unserialize( (string) $raw );
		return is_array( $list ) && in_array( $record['plugin'], $list, true );
	}

	// ─────────────────────────── Warm-up ───────────────────────────

	/**
	 * Book the warm-up after a switch. The new cache starts empty, so the
	 * busiest pages are requested once in the background, through the
	 * preloader's own warm request. The switch never waits for it.
	 *
	 * @return bool Whether it was booked.
	 */
	public static function queue_warmup(): bool {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return false;
		}
		wp_clear_scheduled_hook( self::WARM_HOOK );
		// A little later than now: PHP workers whose opcache still holds the
		// old object-cache.php would warm the old cache.
		$booked = true === wp_schedule_single_event( time() + self::WARM_DELAY, self::WARM_HOOK );
		if ( $booked ) {
			self::update_summary( array( 'warm' => array( 'status' => 'queued', 'at' => time(), 'limit' => self::WARM_LIMIT ) ) );
			if ( function_exists( 'spawn_cron' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				spawn_cron();
			}
		}
		return $booked;
	}

	/**
	 * The warm-up itself (cron). Requests each page once, then counts the
	 * Redis commands of one more home page request for the summary.
	 */
	public static function run_warmup(): void {
		if ( ! Object_Cache::is_our_dropin_present() ) {
			return;
		}
		$urls   = self::top_urls( self::WARM_LIMIT );
		$until  = time() + self::WARM_BUDGET;
		$warmed = 0;
		$failed = 0;
		foreach ( $urls as $url ) {
			if ( time() > $until ) {
				break;
			}
			if ( Preloader::warm_one( $url, 'object cache switch' ) ) {
				++$warmed;
			} else {
				++$failed;
			}
		}
		self::update_summary(
			array(
				'warm'           => array(
					'status' => 'done',
					'at'     => time(),
					'limit'  => self::WARM_LIMIT,
					'urls'   => count( $urls ),
					'warmed' => $warmed,
					'failed' => $failed,
				),
				'after_commands' => self::after_commands(),
			)
		);
	}

	/**
	 * One home page request's command count on xSpeed's cache, after the
	 * warm-up. A request still served by the old cache is not counted as
	 * xSpeed's.
	 *
	 * @return array{commands:?int,reason:string}
	 */
	private static function after_commands(): array {
		$count = Object_Cache_Probe::measure_home();
		if ( null !== $count['commands'] && 'xspeed' !== ( $count['cache'] ?? '' ) ) {
			return array(
				'commands' => null,
				'reason'   => 'old_cache',
				'at'       => time(),
			);
		}
		return $count;
	}

	/**
	 * The pages most worth warming: the home page, the posts page, then
	 * published posts and pages by comment count and then date. There is
	 * no visit log to rank them by.
	 *
	 * @param int $limit Most URLs to return.
	 * @return string[]
	 */
	public static function top_urls( int $limit ): array {
		$urls = array( home_url( '/' ) );
		$blog = (int) get_option( 'page_for_posts' );
		if ( $blog > 0 ) {
			$urls[] = (string) get_permalink( $blog );
		}
		$ids = get_posts(
			array(
				'post_type'        => array( 'post', 'page' ),
				'post_status'      => 'publish',
				'has_password'     => false,
				'orderby'          => array(
					'comment_count' => 'DESC',
					'date'          => 'DESC',
				),
				'numberposts'      => $limit,
				'fields'           => 'ids',
				'suppress_filters' => false,
			)
		);
		foreach ( (array) $ids as $id ) {
			$urls[] = (string) get_permalink( (int) $id );
		}
		$urls = array_values( array_unique( array_filter( $urls, 'strlen' ) ) );
		return array_slice( $urls, 0, max( 1, $limit ) );
	}

	/**
	 * Merge fields into the stored switch summary, when there is one.
	 *
	 * @param array $fields Fields to set.
	 */
	private static function update_summary( array $fields ): void {
		$summary = get_site_option( self::SUMMARY_OPTION, null );
		if ( is_array( $summary ) ) {
			update_site_option( self::SUMMARY_OPTION, array_merge( $summary, $fields ) );
		}
	}

	/**
	 * Numbers for the before/after summary: which cache this request runs
	 * on, its hit ratio so far in this request, and from the Redis server
	 * the keys in the database, the memory it uses and the round trip of a
	 * PING. Redis commands per request come from Object_Cache_Probe, which
	 * reads one home page request's own connection; a server-wide counter
	 * would include every other client.
	 *
	 * @param array $opts Object-cache settings (for the Redis connection).
	 * @return array{backend:string,hits:int,misses:int,ratio:?float,keys:?int,memory:?int,latency_ms:?float,at:int}
	 */
	public static function measure( array $opts ): array {
		$hits   = 0;
		$misses = 0;
		$cache  = $GLOBALS['wp_object_cache'] ?? null;
		if ( is_object( $cache ) ) {
			try {
				if ( method_exists( $cache, 'stats' ) && is_array( $stats = $cache->stats() ) && isset( $stats['hits'] ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found -- read once.
					$hits   = (int) $stats['hits'];
					$misses = (int) ( $stats['misses'] ?? 0 );
				} elseif ( method_exists( $cache, 'metrics' ) && is_object( $metrics = $cache->metrics() ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found -- read once.
					$hits   = (int) ( $metrics->hits ?? 0 );
					$misses = (int) ( $metrics->misses ?? 0 );
				} else {
					$hits   = (int) ( $cache->cache_hits ?? 0 );
					$misses = (int) ( $cache->cache_misses ?? 0 );
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		$keys    = null;
		$memory  = null;
		$latency = null;
		$client  = 'redis' === (string) ( $opts['backend'] ?? 'redis' ) ? Object_Cache::open_redis( $opts ) : null;
		if ( null !== $client ) {
			$size = $client->dbsize();
			$keys = false === $size ? null : (int) $size;
			$info = $client->info( 'memory' );
			if ( is_array( $info ) && isset( $info['used_memory'] ) && is_numeric( $info['used_memory'] ) ) {
				$memory = (int) $info['used_memory'];
			}
			$times = array();
			for ( $i = 0; $i < self::LATENCY_PINGS; $i++ ) {
				$start = microtime( true );
				if ( false === $client->ping() ) {
					break;
				}
				$times[] = ( microtime( true ) - $start ) * 1000;
			}
			if ( array() !== $times ) {
				sort( $times );
				$latency = round( $times[ intdiv( count( $times ), 2 ) ], 2 );
			}
			$client->close();
		}
		return array(
			'backend'    => is_object( $cache ) ? self::cache_name( $cache ) : 'none',
			'hits'       => $hits,
			'misses'     => $misses,
			'ratio'      => $hits + $misses > 0 ? round( $hits / ( $hits + $misses ) * 100, 1 ) : null,
			'keys'       => $keys,
			'memory'     => $memory,
			'latency_ms' => $latency,
			'at'         => time(),
		);
	}

	/**
	 * A short name for the object cache class running this request.
	 *
	 * @param object $cache The object cache.
	 * @return string
	 */
	private static function cache_name( $cache ): string {
		if ( $cache instanceof \XSpeed_Object_Cache ) {
			return 'xSpeed';
		}
		$class = get_class( $cache );
		return 'WP_Object_Cache' === $class ? 'WordPress (not persistent)' : substr( (string) strrchr( '\\' . $class, '\\' ), 1 );
	}

	/**
	 * The last switch from a guarded plugin, with this request's numbers
	 * beside the ones measured before it. Null when there was none, or
	 * xSpeed's object cache is no longer the one installed.
	 *
	 * @return array|null
	 */
	public static function switch_summary(): ?array {
		$summary = get_site_option( self::SUMMARY_OPTION, null );
		if ( ! is_array( $summary ) || empty( $summary['before'] ) || ! Object_Cache::is_our_dropin_present() ) {
			return null;
		}
		$opts             = class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ? (array) Settings_Manager::get( 'object-cache' ) : array();
		$summary['after'] = self::measure( $opts );
		$plugin           = (string) ( $summary['plugin'] ?? '' );
		// While it is active again its keys are its live cache.
		$summary['can_clean'] = '' !== $plugin && ! self::plugin_active( $plugin );
		$summary['needs_confirm'] = '' === (string) ( $summary['prefix'] ?? '' );
		$summary['error_file']    = defined( 'WP_CONTENT_DIR' ) && file_exists( WP_CONTENT_DIR . '/redis-error.php' );
		// Where its keys are, without the connection settings: those hold
		// its Redis password.
		$source            = self::valid_source( $summary['source'] ?? null );
		$summary['source'] = null === $source ? null : array(
			'server'   => $source['server'],
			'database' => $source['database'],
			'prefix'   => $source['prefix'],
		);
		$summary['warm']           = is_array( $summary['warm'] ?? null ) ? $summary['warm'] : null;
		$summary['after_commands'] = is_array( $summary['after_commands'] ?? null ) ? $summary['after_commands'] : null;
		return $summary;
	}

	/** Drop the summary (after Disable, or when the user dismisses it). */
	public static function forget_summary(): void {
		delete_site_option( self::SUMMARY_OPTION );
	}

	/**
	 * Delete the guarded plugin's keys in Redis after a switch. They are
	 * cache data on the server xSpeed now uses. Its settings, transients and
	 * scheduled events are left alone: xSpeed never changes another plugin's
	 * settings, and deleting that plugin from the Plugins screen runs its
	 * own uninstall, which removes them.
	 *
	 * Keys go by its prefix, with SCAN and UNLINK in batches inside a time
	 * budget, never FLUSHDB: other sites and apps can share the database.
	 * xSpeed's own keys are skipped by their exact shapes (see
	 * xspeed_key_filter()) and counted, so the message can say why they are
	 * still there. With no
	 * prefix its keys look like anyone's, so they are only deleted when the
	 * caller confirms nothing else uses the database, and even then ours
	 * are kept.
	 *
	 * A Redis error reply (NOPERM, READONLY, OOM...) stops the sweep: ok and
	 * done are false, code is 'refused', and keys is what was deleted
	 * before it.
	 *
	 * @param array{confirm_unshared?:bool,budget?:float} $args Options.
	 * @return array{ok:bool,message:string,keys:int,done:bool,skipped?:int,code?:string}
	 */
	public static function cleanup_previous( array $args = array() ): array {
		$summary = get_site_option( self::SUMMARY_OPTION, null );
		$result  = array(
			'ok'      => false,
			'message' => '',
			'keys'    => 0,
			'done'    => false,
		);
		if ( ! is_array( $summary ) || ! self::is_guarded( (string) ( $summary['plugin'] ?? '' ) ) ) {
			$result['message'] = __( 'There is no switch to clean up after.', 'xspeed' );
			return $result;
		}
		$label = (string) ( $summary['label'] ?? '' );
		if ( self::plugin_active( (string) $summary['plugin'] ) ) {
			/* translators: %s: plugin name. */
			$result['message'] = sprintf( __( '%s is active again, so its Redis keys are its live cache and were left in place.', 'xspeed' ), $label );
			return $result;
		}

		// Its own server, database and prefix, as recorded at the switch.
		$where = self::cleanup_source( $summary );
		if ( null === $where['source'] ) {
			$result['message'] = $where['error'];
			$result['code']    = $where['code'];
			return $result;
		}
		$source  = $where['source'];
		$prefix  = $source['prefix'];
		$confirm = ! empty( $args['confirm_unshared'] );
		if ( '' === $prefix && ! $confirm ) {
			/* translators: %s: plugin name. */
			$result['message'] = sprintf( __( '%s used no key prefix, so its Redis keys cannot be told apart from other keys in the database. Confirm that nothing else uses this Redis database to delete them.', 'xspeed' ), $label );
			$result['code']    = 'needs_confirm';
			return $result;
		}

		$sweep          = self::sweep_keys( $source['settings'], $prefix, (float) ( $args['budget'] ?? 5.0 ), self::xspeed_salt( $source ) );
		$reached        = 'unreachable' !== $sweep['error'];
		$failed         = '' !== $sweep['error'];
		$result['keys'] = $sweep['deleted'];
		$result['done'] = ! $failed && $sweep['done'];
		$result['ok']   = ! $failed;
		$result['skipped'] = $sweep['skipped'];

		// The summary keeps the running total over every run, so what the
		// panel shows is what was deleted, not what this one call did.
		$before = is_array( $summary['cleanup'] ?? null ) ? (int) ( $summary['cleanup']['keys'] ?? 0 ) : 0;
		$total  = $before + $result['keys'];
		$reason = $failed && $reached ? self::refusal_reason( $sweep['error'] ) : '';

		if ( ! $reached ) {
			$result['code']    = 'unreachable';
			$result['message'] = $total > 0
				? sprintf(
					/* translators: 1: server, 2: database number, 3: Redis keys deleted by earlier runs. */
					__( 'Redis at %1$s, database %2$d, could not be reached, so no keys were deleted this time (%3$d were deleted before). Nothing else was changed. Try again later.', 'xspeed' ),
					$source['server'],
					$source['database'],
					$total
				)
				: sprintf(
					/* translators: 1: server, 2: database number. */
					__( 'Redis at %1$s, database %2$d, could not be reached, so no keys were deleted. Nothing else was changed. Try again later.', 'xspeed' ),
					$source['server'],
					$source['database']
				);
		} elseif ( $failed ) {
			$result['code']    = 'refused';
			$result['message'] = sprintf(
				/* translators: 1: server, 2: database number, 3: why Redis refused, 4: keys deleted by this run, 5: keys deleted by every run, 6: plugin name, 7: key prefix. */
				__( 'The clean-up stopped. Redis at %1$s, database %2$d, refused to delete keys because %3$s. This run deleted %4$d keys (%5$d in total); the rest of %6$s\'s keys under %7$s: are still there. Nothing else was changed.', 'xspeed' ),
				$source['server'],
				$source['database'],
				$reason,
				$result['keys'],
				$total,
				$label,
				$prefix
			);
		} elseif ( $sweep['done'] ) {
			$result['message'] = sprintf(
				/* translators: 1: Redis keys deleted, 2: plugin name. */
				__( 'Deleted %1$d Redis keys left by %2$s. None of its cached values are left.', 'xspeed' ),
				$total,
				$label
			);
		} else {
			$result['message'] = sprintf(
				/* translators: %d: Redis keys deleted so far. */
				__( '%d Redis keys deleted so far. There are more; run the clean-up again to continue.', 'xspeed' ),
				$total
			);
		}
		if ( $sweep['skipped'] > 0 ) {
			$result['message'] .= ' ' . ( '' !== $prefix && self::xspeed_salt( $source ) === $prefix
				? sprintf(
					/* translators: 1: number of keys, 2: key prefix. */
					_n( '%1$d key under %2$s: was kept because it is xSpeed\'s own cache, which uses the same key prefix.', '%1$d keys under %2$s: were kept because they are xSpeed\'s own cache, which uses the same key prefix.', $sweep['skipped'], 'xspeed' ),
					$sweep['skipped'],
					$prefix
				)
				: sprintf(
					/* translators: %d: number of keys. */
					_n( '%d key was kept because it is xSpeed\'s own cache in the same database.', '%d keys were kept because they are xSpeed\'s own cache in the same database.', $sweep['skipped'], 'xspeed' ),
					$sweep['skipped']
				) );
		}
		if ( ! $failed && $sweep['spared'] > 0 ) {
			$result['message'] .= ' ' . sprintf(
				/* translators: 1: plugin name, 2: Redis key. */
				__( 'Its metadata key %2$s was kept, because without it %1$s empties the whole Redis database the next time it starts.', 'xspeed' ),
				$label,
				( '' !== $prefix ? $prefix . ':' : '' ) . self::SPARED_KEYS[0]
			);
		}
		if ( defined( 'WP_CONTENT_DIR' ) && file_exists( WP_CONTENT_DIR . '/redis-error.php' ) ) {
			$result['message'] .= ' ' . __( 'wp-content/redis-error.php is the error page it shows when Redis is down. xSpeed does not use it; delete it if you no longer need it.', 'xspeed' );
		}

		$summary['cleanup'] = array(
			'at'      => time(),
			'reached' => $reached,
			'done'    => $result['done'],
			'keys'    => $total,
			'last'    => $result['keys'],
			'skipped' => $sweep['skipped'],
			'error'   => $reason,
		);
		update_site_option( self::SUMMARY_OPTION, $summary );
		return $result;
	}

	/**
	 * UNLINK the keys under `{prefix}:` (or every key, for no prefix) on the
	 * old plugin's own server and database, skipping xSpeed's own keys in
	 * case the two share it.
	 *
	 * Stops at the first error reply. A denied UNLINK (NOPERM from an ACL, a
	 * READONLY replica) used to count as zero deleted and the sweep still
	 * finished, so the clean-up said none were left while every key stayed.
	 * (#936)
	 *
	 * @param array  $opts   Connection settings of the old plugin's server.
	 * @param string $prefix The old plugin's normalized prefix.
	 * @param float  $budget Seconds to spend before stopping.
	 * @param string $salt   Prefix of xSpeed's own keys, which are kept.
	 * @return array{deleted:int,done:bool,skipped:int,spared:int,error:string}
	 *         deleted: keys removed; skipped: xSpeed's own keys left in place;
	 *         spared: the old plugin's metadata key left in place; error: ''
	 *         when every reply was good, 'unreachable' when no connection was
	 *         made, 'dropped' when it broke without a reply, else the Redis
	 *         error reply.
	 */
	private static function sweep_keys( array $opts, string $prefix, float $budget, string $salt ): array {
		$out    = array(
			'deleted' => 0,
			'done'    => false,
			'skipped' => 0,
			'spared'  => 0,
			'error'   => '',
		);
		$client = Object_Cache::open_redis( $opts );
		if ( null === $client ) {
			$out['error'] = 'unreachable';
			return $out;
		}
		$keep    = self::xspeed_key_filter( $salt, $prefix );
		$spared  = array_map( static fn( $k ) => ( '' !== $prefix ? $prefix . ':' : '' ) . $k, self::SPARED_KEYS );
		$pattern = '' !== $prefix ? self::glob_escape( $prefix ) . ':*' : '*';
		$until   = microtime( true ) + max( 0.5, $budget );
		$cursor  = '0';
		do {
			$step = $client->scan_step( $cursor, $pattern, 500 );
			if ( false === $step ) {
				$out['error'] = '' !== $client->last_error() ? $client->last_error() : 'dropped';
				$client->close();
				return $out;
			}
			list( $cursor, $keys ) = $step;
			$delete                = array();
			foreach ( $keys as $key ) {
				$key = (string) $key;
				if ( in_array( $key, $spared, true ) ) {
					++$out['spared'];
				} elseif ( null !== $keep && 1 === preg_match( $keep, $key ) ) {
					++$out['skipped'];
				} else {
					$delete[] = $key;
				}
			}
			if ( array() !== $delete ) {
				$n = $client->unlink( $delete );
				if ( ! is_int( $n ) ) {
					$out['error'] = '' !== $client->last_error() ? $client->last_error() : 'dropped';
					$client->close();
					return $out;
				}
				$out['deleted'] += $n;
			}
		} while ( '0' !== $cursor && microtime( true ) < $until );
		$client->close();
		$out['done'] = '0' === $cursor;
		return $out;
	}

	/**
	 * Regex for the keys xSpeed's drop-in writes under $salt, or null when
	 * it has none there. Only its real shapes: `{salt}:{G}{blog}.` and the
	 * `{salt}:gen` counter, `{salt}:g{n}:{blog}:` and the
	 * `{salt}:generation` counter before #1181, plus the flat `{salt}:{blog}:` keys of
	 * 1.4.4 and earlier when the salt is not the old plugin's prefix.
	 *
	 * Everything below the salt used to be kept. With xSpeed saved on the old
	 * plugin's exact prefix that was every one of its keys, so the clean-up
	 * deleted nothing and Disable handed it back its stale `alloptions`,
	 * which list it as inactive. Its own keys are `{prefix}:{group}:{key}`,
	 * or `{prefix}:{blog}:{group}:{key}` on multisite, with every `:` in the
	 * key turned into `-`; the flat shape is the multisite one, so it is only
	 * kept when the two prefixes differ. (#936)
	 *
	 * The salt of before the derived salt was shortened (#1181) counts as
	 * xSpeed's too: a drop-in from before the update may still use it, and
	 * the reclaim clears it.
	 *
	 * @param string $salt   xSpeed's key prefix, '' when it is elsewhere.
	 * @param string $prefix The old plugin's prefix.
	 * @return string|null
	 */
	private static function xspeed_key_filter( string $salt, string $prefix ): ?string {
		if ( '' === $salt ) {
			return null;
		}
		$opts = class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ? (array) Settings_Manager::get( 'object-cache' ) : array();
		$own  = array();
		foreach ( array_unique( array( $salt, Object_Cache::legacy_salt( $opts ) ) ) as $ns ) {
			if ( '' === $ns ) {
				continue;
			}
			$flat  = $ns !== $prefix ? '|:[0-9]+:' : '';
			$own[] = preg_quote( $ns, '/' ) . '(?::[A-Z]+(?:[1-9][0-9]*)?\.|:g[0-9]+:[0-9]+:|' . preg_quote( Object_Cache::REDIS_COUNTER_SUFFIX, '/' ) . '\z|' . preg_quote( Object_Cache::LEGACY_COUNTER_SUFFIX, '/' ) . '\z' . $flat . ')';
		}
		return '/\A(?:' . implode( '|', $own ) . ')/';
	}

	/**
	 * What a Redis error reply means for the clean-up, in words. Only the
	 * reply's code is shown: the rest can name the Redis user.
	 *
	 * @param string $error sweep_keys() error.
	 * @return string
	 */
	private static function refusal_reason( string $error ): string {
		if ( 'dropped' === $error ) {
			return __( 'the connection to Redis dropped', 'xspeed' );
		}
		if ( 'unreachable' === $error ) {
			return __( 'Redis could not be reached', 'xspeed' );
		}
		$code = preg_match( '/\A([A-Z]+)/', $error, $m ) ? $m[1] : 'ERR';
		switch ( $code ) {
			case 'NOPERM':
				// The reply names the user too; only the command is read.
				if ( preg_match( "/'(scan|keys)' command/i", $error ) ) {
					return __( 'the Redis user it connects as is not allowed to list these keys (NOPERM)', 'xspeed' );
				}
				return __( 'the Redis user it connects as is not allowed to delete these keys (NOPERM)', 'xspeed' );
			case 'READONLY':
				return __( 'the server is a read-only replica (READONLY)', 'xspeed' );
			case 'OOM':
				return __( 'Redis is out of memory and refused the command (OOM)', 'xspeed' );
			case 'NOAUTH':
			case 'WRONGPASS':
				/* translators: %s: Redis error code. */
				return sprintf( __( 'Redis did not accept the login (%s)', 'xspeed' ), $code );
		}
		/* translators: %s: Redis error code. */
		return sprintf( __( 'Redis answered with an error (%s)', 'xspeed' ), $code );
	}

	/**
	 * Turn off the steps of a guarded plugin's deactivation that would delete
	 * the drop-in and empty the database, for the duration of $callback.
	 *
	 * @param string   $plugin   Plugin basename.
	 * @param callable $callback What runs with the filters in place.
	 * @return mixed The callback's result.
	 */
	private static function with_guard( string $plugin, callable $callback ) {
		$filters = self::GUARDED_DEACTIVATE[ $plugin ] ?? array();
		// One below the end: the plugin logs flushes from a callback at
		// PHP_INT_MAX, and it should see the flush as already refused.
		foreach ( $filters as $filter ) {
			add_filter( $filter, '__return_false', PHP_INT_MAX - 1 );
		}
		try {
			return $callback();
		} finally {
			foreach ( $filters as $filter ) {
				remove_filter( $filter, '__return_false', PHP_INT_MAX - 1 );
			}
		}
	}

	// ───────────────────────── Owner on / off ─────────────────────────

	/**
	 * Take the owner out of the picture.
	 *
	 * @param array $record Switch record.
	 * @return bool
	 */
	private static function owner_off( array $record ): bool {
		switch ( $record['strategy'] ) {
			case self::STRATEGY_DEACTIVATE:
				self::load_plugin_api();
				// Silent is false on purpose: the plugin's deactivation hook is
				// what removes its drop-in (and Redis Object Cache flushes).
				// A guarded plugin runs it with the file delete and the
				// FLUSHDB held back; remove_foreign() takes the file next.
				self::with_guard(
					$record['plugin'],
					static function () use ( $record ): void {
						deactivate_plugins( $record['plugin'], false, $record['network'] );
					}
				);
				return ! self::plugin_active( $record['plugin'] );
			case self::STRATEGY_FEATURE_OFF:
				// Only a 1.4.x record gets here. Its setting is not ours to save.
				return self::owner_is_off( $record );
			case self::STRATEGY_REPLACE:
				return true;
		}
		return false;
	}

	/**
	 * Whether the owner is still out of the picture.
	 *
	 * @param array $record Switch record.
	 * @return bool
	 */
	private static function owner_is_off( array $record ): bool {
		switch ( $record['strategy'] ) {
			case self::STRATEGY_DEACTIVATE:
				return ! self::plugin_active( $record['plugin'] );
			case self::STRATEGY_FEATURE_OFF:
				return ! self::adapter_enabled( self::FEATURE_OFF[ $record['plugin'] ] ?? '' );
		}
		return true;
	}

	/**
	 * Put the owner and its file back. Used by rollback and by restore.
	 *
	 * Order matters. Ours goes first, so a plugin that writes its drop-in on
	 * activation finds the slot empty. Then the owner's namespace is cleared,
	 * while nothing can be writing to it: it holds a snapshot from the switch
	 * (`active_plugins` without it, from requests that were already running),
	 * and a plugin restored onto that reads itself as inactive. Then the
	 * owner, and its file only once the owner is back: a drop-in loads its
	 * plugin's code, so putting it back for a plugin deleted in the meantime
	 * would fatal every request.
	 *
	 * @param array $record Switch record.
	 * @return string '' when everything is back, otherwise what is not:
	 *                'ours' (our drop-in would not go), 'owner' (the plugin or
	 *                its object cache would not come back, or is not in the
	 *                stored active list), 'file' (its drop-in could not be put
	 *                back), 'setting' (a 1.4.x switch turned the plugin's
	 *                object cache setting off, and only the administrator
	 *                turns it back on), 'stale' (a guarded plugin's old values could not
	 *                be cleared, so it was left off), 'stale_on' (it is back,
	 *                but the last clear failed).
	 */
	private static function put_back( array $record ): string {
		if ( Object_Cache::is_our_dropin_present() && ! Object_Cache::remove_dropin() ) {
			return 'ours';
		}

		$cleared = self::clean_namespace( $record );
		// A guarded plugin brought back onto the values it cached before the
		// switch reads `active_plugins` without itself and reports inactive.
		// If they cannot be cleared it stays off. (#936)
		if ( $cleared < 0 && self::is_guarded( $record['plugin'] ) ) {
			return 'stale';
		}

		// Checked again at the last moment: the key can be evicted between
		// Disable's first check and here, and the plugin's first load would
		// then run FLUSHDB. (#1130)
		if ( self::is_guarded( $record['plugin'] ) && '' !== self::metadata_check() ) {
			return 'meta';
		}

		$back = false;
		switch ( $record['strategy'] ) {
			case self::STRATEGY_DEACTIVATE:
				self::load_plugin_api();
				if ( '' !== $record['plugin'] && ! self::plugin_active( $record['plugin'] ) ) {
					// Silent: this restores the state of moments (or one
					// switch) ago, not a fresh install, so the plugin's
					// first-run side effects (redirects, notices) do not apply.
					$result = activate_plugin( $record['plugin'], '', $record['network'], true );
					$back   = ! is_wp_error( $result ) && self::plugin_active( $record['plugin'] );
				} else {
					$back = '' !== $record['plugin'];
				}
				break;
			case self::STRATEGY_FEATURE_OFF:
				/*
				 * A 1.4.x switch saved the plugin's object cache as off. Turning
				 * it back on is a settings write too, so it is left to the
				 * administrator. Once it is on, the plugin is back in charge
				 * and only its file may be missing; while it is off there is
				 * nothing to hand back to. (#994)
				 */
				if ( ! self::plugin_active( $record['plugin'] ) || self::owner_is_off( $record ) ) {
					self::$owner = null;
					return 'setting';
				}
				$back = true;
				break;
			case self::STRATEGY_REPLACE:
				// Only a rollback gets here: the switch failed moments ago, so
				// the file it removed is still the right one.
				$back = true;
				break;
		}
		self::$owner = null;
		if ( ! $back ) {
			return 'owner';
		}

		$path = self::dropin_path();
		if ( ! file_exists( $path ) && ! self::copy_backup( $record ) ) {
			return 'file';
		}
		clearstatcache( true, $path );
		// LiteSpeed writes its own drop-in when its object cache comes back
		// on; the others need the copy. Either way it has to be there now.
		if ( ! file_exists( $path ) ) {
			return 'file';
		}
		if ( self::STRATEGY_REPLACE === $record['strategy'] ) {
			return '';
		}

		// Success is what the next request will see, not what this one
		// remembers: the plugin in the active list as stored, and its own
		// drop-in in the slot.
		if ( self::STRATEGY_DEACTIVATE === $record['strategy'] && ! self::active_in_database( $record ) ) {
			return 'owner';
		}
		self::$owner = null;
		$now         = self::owner();
		self::$owner = null;
		if ( 'foreign' !== $now['state'] || ( '' !== $now['plugin'] && $now['plugin'] !== $record['plugin'] ) ) {
			return 'file';
		}
		// Anything written to its namespace while it came back, by a request
		// still running on the old cache, is cleared once more.
		if ( self::is_guarded( $record['plugin'] ) && self::clean_namespace( $record ) < 0 ) {
			return 'stale_on';
		}
		return '';
	}

	/**
	 * Copy the switch's backup into wp-content/object-cache.php.
	 *
	 * @param array $record Switch record.
	 * @return bool
	 */
	private static function copy_backup( array $record ): bool {
		if ( '' === $record['backup'] || ! is_readable( $record['backup'] ) ) {
			return false;
		}
		$fs    = Object_Cache::filesystem();
		$bytes = $fs ? $fs->get_contents( $record['backup'] ) : false;
		$ok    = is_string( $bytes ) && $fs->put_contents( self::dropin_path(), self::backup_bytes( $bytes ), FS_CHMOD_FILE );
		clearstatcache( true, self::dropin_path() );
		Object_Cache::invalidate_compiled( self::dropin_path() );
		return $ok && file_exists( self::dropin_path() );
	}

	// ─────────────────────── Outgoing namespace ───────────────────────

	/**
	 * Delete the outgoing plugin's cached values, and only those.
	 *
	 * Never through its wp_cache_flush(): Redis Object Cache and LiteSpeed
	 * flush with FLUSHDB, which wipes every other site and app sharing the
	 * database. Each known owner's key layout is matched instead. W3TC is
	 * handled in put_back(), where its own versioned flush is scoped.
	 *
	 * @param array $record Switch record.
	 * @return int Keys deleted, or -1 when there was nothing we could clear.
	 */
	public static function clean_namespace( array $record ): int {
		switch ( $record['plugin'] ) {
			case 'redis-cache/redis-cache.php':
				return self::redis_delete( self::redis_object_cache_server(), self::redis_object_cache_patterns() );
			case 'litespeed-cache/litespeed-cache.php':
				$server = self::litespeed_server();
				return null === $server ? -1 : self::redis_delete( $server, array( self::glob_escape( self::litespeed_prefix() ) . '*' ) );
		}
		if ( self::is_guarded( $record['plugin'] ) ) {
			return self::clean_source( $record );
		}
		return -1;
	}

	/**
	 * Redis Object Cache's key patterns for this site.
	 *
	 * Its keys are `{salt}{prefix}:{group}:{key}` (fast_build_key()). The
	 * salt is WP_REDIS_PREFIX, else the env var, else WP_CACHE_KEY_SALT.
	 * The prefix is the table prefix on a single site, and the blog id (or
	 * empty for global groups) on multisite.
	 *
	 * @return string[]
	 */
	public static function redis_object_cache_patterns(): array {
		$salt = '';
		if ( defined( 'WP_REDIS_PREFIX' ) ) {
			$salt = (string) constant( 'WP_REDIS_PREFIX' );
		} elseif ( false !== getenv( 'WP_REDIS_PREFIX' ) ) {
			$salt = (string) getenv( 'WP_REDIS_PREFIX' );
		} elseif ( defined( 'WP_CACHE_KEY_SALT' ) ) {
			$salt = (string) constant( 'WP_CACHE_KEY_SALT' );
		}
		$salt = self::glob_escape( trim( $salt ) );

		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
			// With a salt, everything under it is this network's.
			if ( '' !== $salt ) {
				return array( $salt . '*' );
			}
			$patterns = array( ':*' );
			foreach ( (array) get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $id ) {
				$patterns[] = (int) $id . ':*';
			}
			return $patterns;
		}

		global $table_prefix;
		$prefix = trim( (string) $table_prefix, '_-:$' );
		return array( $salt . self::glob_escape( $prefix ) . ':*' );
	}

	/**
	 * The Redis server Redis Object Cache uses, from its own constants.
	 *
	 * @return array{host:string,port:int,user:string,password:string,database:int,timeout:float}
	 */
	private static function redis_object_cache_server(): array {
		$scheme = defined( 'WP_REDIS_SCHEME' ) ? (string) constant( 'WP_REDIS_SCHEME' ) : 'tcp';
		$host   = defined( 'WP_REDIS_HOST' ) ? (string) constant( 'WP_REDIS_HOST' ) : '127.0.0.1';
		if ( 0 === strcasecmp( $scheme, 'unix' ) && defined( 'WP_REDIS_PATH' ) ) {
			$host = (string) constant( 'WP_REDIS_PATH' );
		}
		$password = defined( 'WP_REDIS_PASSWORD' ) ? constant( 'WP_REDIS_PASSWORD' ) : '';
		$user     = '';
		if ( is_array( $password ) ) {
			$parts    = array_values( $password );
			$user     = count( $parts ) > 1 ? (string) $parts[0] : '';
			$password = (string) ( count( $parts ) > 1 ? $parts[1] : ( $parts[0] ?? '' ) );
		}
		if ( defined( 'WP_REDIS_USERNAME' ) ) {
			$user = (string) constant( 'WP_REDIS_USERNAME' );
		}
		return array(
			'host'     => $host,
			'port'     => defined( 'WP_REDIS_PORT' ) ? (int) constant( 'WP_REDIS_PORT' ) : 6379,
			'user'     => $user,
			'password' => (string) $password,
			'database' => defined( 'WP_REDIS_DATABASE' ) ? (int) constant( 'WP_REDIS_DATABASE' ) : 0,
			'timeout'  => 1.0,
		);
	}

	/**
	 * LiteSpeed's key prefix: LSOC_PREFIX, which it derives from the path of
	 * its own object-cache class unless wp-config sets it.
	 *
	 * @return string
	 */
	public static function litespeed_prefix(): string {
		if ( defined( 'LSOC_PREFIX' ) ) {
			return (string) constant( 'LSOC_PREFIX' );
		}
		$file = ( defined( 'WP_PLUGIN_DIR' ) ? (string) WP_PLUGIN_DIR : '' ) . '/litespeed-cache/src/object-cache-wp.cls.php';
		$real = realpath( $file );
		return substr( md5( false !== $real ? $real : $file ), -5 );
	}

	/**
	 * The Redis server LiteSpeed's object cache is set to, or null when it
	 * uses Memcached (no key enumeration) or its settings cannot be read.
	 *
	 * @return array|null
	 */
	private static function litespeed_server(): ?array {
		if ( ! has_filter( 'litespeed_conf' ) ) {
			return null;
		}
		$conf = static function ( string $key ) {
			return apply_filters( 'litespeed_conf', $key );
		};
		if ( 1 !== (int) $conf( 'object-kind' ) ) {
			return null;
		}
		return array(
			'host'     => (string) $conf( 'object-host' ),
			'port'     => (int) $conf( 'object-port' ),
			'user'     => (string) $conf( 'object-user' ),
			'password' => (string) $conf( 'object-pswd' ),
			'database' => (int) $conf( 'object-db_id' ),
			'timeout'  => 1.0,
		);
	}

	/**
	 * SCAN-delete keys matching the patterns on one Redis server. phpredis
	 * when loaded (it reaches a unix socket as a bare path with port 0),
	 * otherwise our own client.
	 *
	 * @param array    $server   host, port, user, password, database, timeout.
	 * @param string[] $patterns SCAN MATCH patterns, already escaped.
	 * @return int Keys deleted, or -1 on a connection failure.
	 */
	private static function redis_delete( array $server, array $patterns ): int {
		$host = (string) $server['host'];
		if ( '' === $host || array() === $patterns ) {
			return -1;
		}
		$socket = '/' === substr( $host, 0, 1 ) || 0 === stripos( $host, 'unix:' );
		if ( $socket && 0 === stripos( $host, 'unix:' ) ) {
			$host = '/' . ltrim( substr( $host, 5 ), '/' );
		}
		$deleted = 0;

		try {
			if ( class_exists( '\\Redis' ) ) {
				$redis = new \Redis();
				if ( ! @$redis->connect( $host, $socket ? 0 : (int) $server['port'], (float) $server['timeout'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a dead server is a -1, not a warning on the page.
					return -1;
				}
				if ( '' !== $server['user'] ) {
					@$redis->auth( array( 'user' => $server['user'], 'pass' => $server['password'] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same.
				} elseif ( '' !== $server['password'] ) {
					@$redis->auth( $server['password'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same.
				}
				if ( $server['database'] > 0 ) {
					$redis->select( (int) $server['database'] );
				}
				$redis->setOption( \Redis::OPT_SCAN, \Redis::SCAN_RETRY );
				foreach ( $patterns as $pattern ) {
					$it = null;
					do {
						$keys = $redis->scan( $it, $pattern, 500 );
						if ( is_array( $keys ) && array() !== $keys ) {
							$deleted += (int) $redis->del( $keys );
						}
					} while ( $it > 0 );
				}
				$redis->close();
				return $deleted;
			}

			$client = new Redis_Client( $host, (int) $server['port'], (float) $server['timeout'], false );
			if ( ! $client->connect() ) {
				return -1;
			}
			if ( '' !== $server['password'] || '' !== $server['user'] ) {
				$client->auth( (string) $server['password'], (string) $server['user'] );
			}
			if ( $server['database'] > 0 ) {
				$client->select( (int) $server['database'] );
			}
			foreach ( $patterns as $pattern ) {
				$deleted += max( 0, $client->delete_by_pattern( $pattern ) );
			}
			$client->close();
			return $deleted;
		} catch ( \Throwable $e ) {
			return -1;
		}
	}

	/**
	 * Escape Redis glob metacharacters in a literal key segment.
	 *
	 * @param string $literal Literal text.
	 * @return string
	 */
	private static function glob_escape( string $literal ): string {
		return str_replace(
			array( '\\', '*', '?', '[', ']' ),
			array( '\\\\', '\\*', '\\?', '\\[', '\\]' ),
			$literal
		);
	}

	/**
	 * Undo a switch that failed part way.
	 *
	 * @param array $record Switch record.
	 * @param array $steps  Steps reached.
	 * @return string '' when everything is back, else put_back()'s problem.
	 */
	private static function rollback( array $record, array $steps ): string {
		if ( ! empty( $steps['wp_config'] ) || ! empty( $steps['drop_in'] ) ) {
			Object_Cache::remove_wp_config();
		}
		return self::put_back( $record );
	}

	/**
	 * What a failed put-back left behind, worded for the user. A rollback
	 * or restore must never claim the previous setup is back when it is not.
	 *
	 * @param array  $record  Switch record.
	 * @param string $problem One of the put_back() problem codes.
	 * @return string
	 */
	private static function put_back_message( array $record, string $problem ): string {
		if ( 'setting' === $problem ) {
			$adapter = self::FEATURE_OFF[ $record['plugin'] ] ?? 'w3tc';
			return sprintf(
				/* translators: 1: plugin name, 2: where its object cache setting is. */
				__( "xSpeed's object cache is off. To use the object cache of %1\$s again, turn it back on in %1\$s (%2\$s). xSpeed does not change another plugin's settings.", 'xspeed' ),
				$record['label'],
				self::feature_setting_location( $adapter )
			);
		}
		if ( 'owner' === $problem ) {
			return sprintf(
				/* translators: %s: plugin name. */
				__( '%s could not be turned back on (is it still installed?), so its object-cache.php was not put back. WordPress is using its built-in cache.', 'xspeed' ),
				$record['label']
			);
		}
		if ( 'file' === $problem ) {
			return sprintf(
				/* translators: %s: plugin name. */
				__( '%s is on again, but its object-cache.php could not be put back (is wp-content writable?), so the site has no object cache. Turn its object cache on again from its settings.', 'xspeed' ),
				$record['label']
			);
		}
		if ( 'stale' === $problem ) {
			return sprintf(
				/* translators: %s: plugin name. */
				__( 'The values %s cached in Redis before the switch could not be cleared, so it was left off: it would have started from them and read itself as inactive. WordPress is using its built-in cache.', 'xspeed' ),
				$record['label']
			);
		}
		if ( 'meta' === $problem ) {
			return self::metadata_message( $record['label'], self::metadata_check() );
		}
		if ( 'stale_on' === $problem ) {
			return sprintf(
				/* translators: %s: plugin name. */
				__( '%s is on again, but Redis could not be reached to clear what was cached while it came back. Flush its cache from its own settings.', 'xspeed' ),
				$record['label']
			);
		}
		return __( "xSpeed's object-cache.php could not be removed, so the previous plugin was not put back. Check that wp-content is writable.", 'xspeed' );
	}

	// ─────────────────────── LiteSpeed / W3TC ───────────────────────

	/**
	 * Whether the plugin's own settings can be read.
	 *
	 * @param string $adapter litespeed|w3tc.
	 * @return bool
	 */
	private static function adapter_available( string $adapter ): bool {
		if ( 'litespeed' === $adapter ) {
			return class_exists( '\\LiteSpeed\\Conf' );
		}
		if ( 'w3tc' === $adapter ) {
			return class_exists( '\\W3TC\\Dispatcher' ) && method_exists( '\\W3TC\\Dispatcher', 'config' );
		}
		return false;
	}

	/**
	 * Whether the plugin's object cache is on.
	 *
	 * @param string $adapter litespeed|w3tc.
	 * @return bool
	 */
	private static function adapter_enabled( string $adapter ): bool {
		if ( ! self::adapter_available( $adapter ) ) {
			return false;
		}
		try {
			if ( 'litespeed' === $adapter ) {
				return (bool) apply_filters( 'litespeed_conf', 'object' );
			}
			return (bool) \W3TC\Dispatcher::config()->get_boolean( 'objectcache.enabled' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Where the plugin's own object cache switch is, for the refusal.
	 *
	 * @param string $adapter litespeed|w3tc.
	 * @return string
	 */
	/**
	 * Where to turn the plugin's object cache back on after a 1.4.x switch,
	 * which saved it off; '' for any other switch. Disable cannot do it for
	 * the admin, so the panel says where before and after. (#994)
	 *
	 * @param array $record The switch record.
	 */
	public static function legacy_setting_location( array $record ): string {
		if ( self::STRATEGY_FEATURE_OFF !== ( $record['strategy'] ?? '' ) ) {
			return '';
		}
		return self::feature_setting_location( self::FEATURE_OFF[ (string) ( $record['plugin'] ?? '' ) ] ?? 'w3tc' );
	}

	private static function feature_setting_location( string $adapter ): string {
		if ( 'litespeed' === $adapter ) {
			return __( 'LiteSpeed Cache > Cache > Object', 'xspeed' );
		}
		return __( 'Performance > General Settings > Object Cache', 'xspeed' );
	}

	// ──────────────────────────── Files ────────────────────────────

	/** @return string wp-content/object-cache.php, or '' before WP is set up. */
	private static function dropin_path(): string {
		return defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/object-cache.php' : '';
	}

	/**
	 * Copy the current drop-in into uploads/xspeed-backups/. Resolves a
	 * symlink so the backup holds the code, not a dangling link.
	 *
	 * @return string Backup path, or '' on failure.
	 */
	private static function backup(): string {
		return self::backup_file( self::dropin_path() );
	}

	/**
	 * Keep a copy of a drop-in in uploads/xspeed-backups/ that the web server
	 * never shows. Also used by a plain Enable over a foreign drop-in.
	 *
	 * @param string $path The drop-in to copy.
	 * @return string The copy's path, '' when none was written.
	 */
	public static function backup_file( string $path ): string {
		$fs = Object_Cache::filesystem();
		if ( ! $fs || '' === $path ) {
			return '';
		}
		$upload = wp_upload_dir( null, false );
		$dir    = ! empty( $upload['basedir'] ) ? trailingslashit( (string) $upload['basedir'] ) . 'xspeed-backups' : '';
		if ( '' === $dir || ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) ) {
			return '';
		}
		$source = is_link( $path ) ? (string) realpath( $path ) : $path;
		$bytes  = '' === $source ? false : @file_get_contents( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a local file; an unreadable one means no backup, reported by the caller.
		if ( ! is_string( $bytes ) ) {
			return '';
		}
		// Host drop-ins often carry Redis credentials, and uploads is public:
		// a .php.bak was served as plain text (#1071). The copy is a .php file
		// that exits before its first byte, under a name nobody can guess,
		// in a folder with no listing. copy_backup() strips the guard.
		if ( ! $fs->exists( $dir . '/index.php' ) ) {
			$fs->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
		}
		$target = $dir . '/object-cache.foreign-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 12, false, false ) . '.php';
		if ( ! $fs->put_contents( $target, self::BACKUP_GUARD . $bytes, FS_CHMOD_FILE ) ) {
			return '';
		}
		return $target;
	}

	/** First line of a backup, so a request for the file runs nothing and shows nothing. */
	private const BACKUP_GUARD = "<?php exit; ?>\n";

	/**
	 * The drop-in a backup holds: without the guard, or as it is for a
	 * .php.bak written before the guard.
	 *
	 * @param string $bytes Backup file contents.
	 * @return string
	 */
	private static function backup_bytes( string $bytes ): string {
		return 0 === strpos( $bytes, self::BACKUP_GUARD ) ? (string) substr( $bytes, strlen( self::BACKUP_GUARD ) ) : $bytes;
	}

	/**
	 * Remove a foreign drop-in the owner left in place.
	 *
	 * @return bool Whether the slot is now free of foreign files.
	 */
	private static function remove_foreign(): bool {
		$path = self::dropin_path();
		if ( '' === $path || ( ! file_exists( $path ) && ! is_link( $path ) ) ) {
			return true;
		}
		if ( Object_Cache::is_our_dropin_present() ) {
			return true;
		}
		wp_delete_file( $path );
		clearstatcache( true, $path );
		Object_Cache::invalidate_compiled( $path );
		return ! file_exists( $path ) && ! is_link( $path );
	}

	/**
	 * Redis Object Cache's deactivation hook runs FLUSHDB, emptying the whole
	 * Redis database for every site and app that shares it, and the switch
	 * is what deactivates it. For the rest of this request its hook is
	 * taken off just before it would run. Its other two steps are covered:
	 * remove_foreign() deletes its drop-in, and its metrics job is cleared
	 * here. Its own keys are deleted by clean_outgoing_namespace(). (#994)
	 *
	 * @param string $plugin The owner's plugin basename.
	 */
	private static function hold_back_owner_flush( string $plugin ): void {
		if ( 'redis-cache/redis-cache.php' === $plugin ) {
			add_action( 'deactivate_plugin', array( __CLASS__, 'skip_owner_flush' ), 9 );
		}
	}

	/**
	 * `deactivate_plugin` callback, one priority ahead of Redis Object Cache.
	 *
	 * @param string $plugin Plugin being deactivated.
	 */
	public static function skip_owner_flush( $plugin ): void {
		global $wp_filter;
		if ( 'redis-cache/redis-cache.php' !== $plugin || ! isset( $wp_filter['deactivate_plugin'] ) || ! $wp_filter['deactivate_plugin'] instanceof \WP_Hook ) {
			return;
		}
		foreach ( $wp_filter['deactivate_plugin']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				if ( is_array( $fn ) && is_object( $fn[0] ) && 'on_deactivation' === $fn[1] && 'Rhubarb\\RedisCache\\Plugin' === get_class( $fn[0] ) ) {
					remove_action( 'deactivate_plugin', $fn, $priority );
					if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
						wp_clear_scheduled_hook( 'rediscache_discard_metrics' );
					}
				}
			}
		}
	}

	// ─────────────────────────── Plugins ───────────────────────────

	/** Make the plugin functions available outside wp-admin (REST, CLI). */
	private static function load_plugin_api(): void {
		if ( ! function_exists( 'is_plugin_active' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	/** @return string[] Active plugin basenames, site and network. */
	private static function active_plugins(): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_values( array_unique( array_filter( array_map( 'strval', $active ) ) ) );
	}

	/**
	 * @param string $plugin Plugin basename.
	 * @return bool
	 */
	private static function plugin_active( string $plugin ): bool {
		return in_array( $plugin, self::active_plugins(), true );
	}

	/**
	 * @param string $plugin Plugin basename.
	 * @return bool
	 */
	private static function network_active( string $plugin ): bool {
		if ( '' === $plugin || ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return false;
		}
		return array_key_exists( $plugin, (array) get_site_option( 'active_sitewide_plugins', array() ) );
	}

	/**
	 * An active plugin living in the given folder, or ''.
	 *
	 * @param string $folder Plugin folder name.
	 * @return string
	 */
	private static function plugin_in_folder( string $folder ): string {
		foreach ( self::active_plugins() as $plugin ) {
			if ( dirname( $plugin ) === $folder ) {
				return $plugin;
			}
		}
		return '';
	}

	/**
	 * Whether the current user may turn the owner off. WP-CLI runs as the
	 * site operator and has no current user.
	 *
	 * An MCP call has no current user either, so current_user_can() refused
	 * every switch made over MCP, a granted one included, with "You do not
	 * have permission". It is checked against the person the call acts for
	 * instead (Mcp_Principal: the approver, or the credential's owner), the
	 * same authority the dispatcher already checked through the objcache
	 * command's `capabilities`.
	 *
	 * @param array $owner Owner record.
	 * @return bool
	 */
	private static function can_manage( array $owner ): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		if ( self::STRATEGY_REPLACE === $owner['strategy'] ) {
			$caps = array( 'manage_options' );
		} else {
			$caps = self::network_active( $owner['plugin'] )
				? array( 'manage_network_plugins' )
				: array( 'activate_plugins' );
		}
		if ( class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Tools' ) && \XSpeed\Modules\Mcp\Mcp_Tools::in_dispatch() ) {
			return \XSpeed\Modules\Mcp\Mcp_Principal::can( $caps );
		}
		return current_user_can( $caps[0] );
	}

	/**
	 * Display name for a plugin basename.
	 *
	 * @param string $plugin Plugin basename.
	 * @return string
	 */
	private static function plugin_label( string $plugin ): string {
		if ( isset( self::OBJECT_CACHE_ONLY[ $plugin ] ) ) {
			return self::OBJECT_CACHE_ONLY[ $plugin ];
		}
		if ( class_exists( __NAMESPACE__ . '\\Cache_Plugin_Catalog' ) ) {
			foreach ( Cache_Plugin_Catalog::all() as $file => $entry ) {
				if ( $file === $plugin && ! empty( $entry['label'] ) ) {
					return (string) $entry['label'];
				}
			}
		}
		$dir  = defined( 'WP_PLUGIN_DIR' ) ? (string) WP_PLUGIN_DIR : '';
		$name = '' !== $dir ? self::header_value( (string) @file_get_contents( $dir . '/' . $plugin, false, null, 0, 8192 ), 'Plugin Name' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- reading a local plugin header.
		return '' !== $name ? $name : $plugin;
	}

	/**
	 * Display name from the drop-in's own header.
	 *
	 * @param string $contents Drop-in contents.
	 * @return string
	 */
	private static function header_label( string $contents ): string {
		return self::header_value( $contents, 'Plugin Name' );
	}

	/**
	 * One WordPress file-header field.
	 *
	 * @param string $contents File contents (the first few KB are enough).
	 * @param string $field    Header field name.
	 * @return string
	 */
	private static function header_value( string $contents, string $field ): string {
		if ( '' === $contents ) {
			return '';
		}
		if ( preg_match( '/^[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':(.*)$/mi', substr( $contents, 0, 8192 ), $m ) ) {
			return trim( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) );
		}
		return '';
	}
}
