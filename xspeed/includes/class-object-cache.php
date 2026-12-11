<?php
/**
 * Object_Cache — read-only detector + flusher + wp-config snippet
 * generator for the persistent object cache.
 *
 * We deliberately do NOT install our own object-cache.php drop-in
 * from this Free release — that's invasive, has many failure modes
 * (auth, TLS, cluster vs single, Redis vs Predis vs phpredis,
 * Memcache vs Memcached), and changes how every site reads/writes
 * persistent state. The Free plugin's role is:
 *
 *   1. Tell the user whether a drop-in is currently active and
 *      which backend it appears to be.
 *   2. Provide a Flush button that calls wp_cache_flush() — which
 *      works regardless of which drop-in is installed.
 *   3. Save backend-config values (host, port, password, etc.) and
 *      render a wp-config.php snippet the user can paste, so the
 *      flow is "configure here → copy snippet → install drop-in"
 *      without us writing to wp-config ourselves.
 *
 * The Pro plugin (or a later Free release once well tested) can
 * ship a drop-in that consumes these saved values automatically.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Object_Cache {

	/**
	 * Inspect the runtime + filesystem for a persistent object cache.
	 *
	 * @return array{
	 *   drop_in_installed: bool,
	 *   drop_in_is_ours: bool,   // installed AND carries our tag
	 *   drop_in_path: string,
	 *   drop_in_label: string,
	 *   backend: string,        // redis|memcached|apcu|wp_default|unknown
	 *   wp_cache_active: bool,  // wp_using_ext_object_cache
	 *   degraded: bool,         // ours is installed but NOT persisting
	 *   persistent: bool,       // ours is installed AND persisting
	 *   class_available: array<string,bool>
	 * }
	 */
	public static function detect( bool $with_owner = false ): array {
		$dropin       = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/object-cache.php' : '';
		$has_drop_in  = '' !== $dropin && file_exists( $dropin );
		$label        = $has_drop_in ? self::sniff_drop_in_label( $dropin ) : '';
		$ext_in_use   = function_exists( 'wp_using_ext_object_cache' ) ? (bool) wp_using_ext_object_cache() : false;

		// When OUR drop-in is the live one it exposes whether it actually
		// connected a persistent backend. A drop-in that's installed but
		// degraded reports wp_using_ext_object_cache()=true yet persists
		// nothing — the silent failure that makes a site slow. Read the honest
		// state straight off the running instance. (FBS-82210)
		$degraded   = false;
		$persistent = false;
		$runtime    = array();
		if ( $has_drop_in && isset( $GLOBALS['wp_object_cache'] ) && is_object( $GLOBALS['wp_object_cache'] ) ) {
			$oc = $GLOBALS['wp_object_cache'];
			if ( method_exists( $oc, 'is_persistent' ) ) {
				$persistent = (bool) $oc->is_persistent();
				$degraded   = ! $persistent;
			}
			if ( method_exists( $oc, 'status' ) ) {
				$runtime = (array) $oc->status();
			}
		}
		// A degraded drop-in keeps wp_using_ext_object_cache() on (it stores
		// transients in the database itself), and it is the cache in use
		// even where something else turned the flag off.
		if ( $degraded ) {
			$ext_in_use = true;
		}

		// Class sniffer — independent of any plugin. Tells us what's
		// available to actually use, separate from what's wired up.
		$class_available = array(
			'Redis'     => class_exists( '\\Redis' ),
			'Memcached' => class_exists( '\\Memcached' ),
			'Memcache'  => class_exists( '\\Memcache' ),
			'APCu'      => function_exists( 'apcu_enabled' ) && @apcu_enabled(),
		);

		$backend = 'unknown';
		if ( ! $ext_in_use ) {
			$backend = 'wp_default';
		} elseif ( $has_drop_in ) {
			// Authoritative source first: our own drop-in records the chosen
			// backend in the XSPEED_OC_BACKEND constant (written to wp-config
			// on enable). The drop-in label is the generic
			// "XSPEED_OBJECT_CACHE_DROPIN" and does NOT contain the backend
			// name, so the label sniff below would always yield "unknown" for
			// our drop-in — read the constant instead. (FBS-82111)
			if ( defined( 'XSPEED_OC_BACKEND' ) && '' !== (string) constant( 'XSPEED_OC_BACKEND' ) ) {
				$backend = strtolower( (string) constant( 'XSPEED_OC_BACKEND' ) );
			} elseif ( self::is_our_dropin_present() ) {
				// No define when wp-config.php could not be written: the
				// drop-in then runs from the sidecar, and its label no longer
				// names a backend. Ask it the way it asks itself. (#1071)
				$backend = function_exists( 'xspeed_oc_config' ) ? strtolower( (string) xspeed_oc_config( 'backend', '' ) ) : '';
				if ( '' === $backend ) {
					$sidecar = self::read_sidecar();
					$backend = isset( $sidecar['backend'] ) ? strtolower( (string) $sidecar['backend'] ) : 'unknown';
				}
			} else {
				// Foreign drop-in (W3TC / Redis Object Cache / …): best-effort
				// guess from the label, which usually names the backend.
				$lc = strtolower( $label );
				if ( false !== strpos( $lc, 'redis' ) ) {
					$backend = 'redis';
				} elseif ( false !== strpos( $lc, 'memcached' ) || false !== strpos( $lc, 'memcache' ) ) {
					$backend = 'memcached';
				} elseif ( false !== strpos( $lc, 'apcu' ) ) {
					$backend = 'apcu';
				}
			}
		}

		return array(
			'drop_in_installed' => $has_drop_in,
			// Whether the installed drop-in is OURS. A foreign one (W3TC,
			// Redis Object Cache, LiteSpeed) means the object cache belongs to
			// another plugin: we must not offer to configure or disable it,
			// and "installed" must not be read as "xSpeed is running".
			'drop_in_is_ours'   => $has_drop_in && self::is_our_dropin_present(),
			'drop_in_path'      => $dropin,
			'drop_in_label'     => $label,
			'backend'           => $backend,
			'wp_cache_active'   => $ext_in_use,
			'degraded'          => $degraded,
			'persistent'        => $persistent,
			'class_available'   => $class_available,
			// Who owns a foreign drop-in and how a switch would go, so every
			// surface can offer it (or say why not) the same way. (#686)
			// Only on request: it reads plugin folders, and module status
			// calls detect() on dashboard loads.
			'owner'             => $with_owner && $has_drop_in && ! self::is_our_dropin_present() ? Object_Cache_Takeover::owner() : null,
			// The plugin a switch replaced, which Disable can put back.
			'previous_owner'    => self::previous_owner(),
			// Why the running drop-in is not using its backend, '' when it
			// is: disabled, backoff, connect_failed, auth_failed,
			// select_failed, timeout, connection_lost, stale_after_outage,
			// tls_failed, sentinel_failed, cluster_failed, topology_changed
			// or topology_unavailable. (#934, #979, #938)
			'reason'            => (string) ( $runtime['reason'] ?? '' ),
			// What the reason is about: the OpenSSL error for tls_failed, the
			// service or slot no server named for sentinel_failed and
			// cluster_failed. (#685, #938)
			'reason_detail'     => (string) ( $runtime['detail'] ?? '' ),
			// During a backoff, what started it (tls_failed, timeout ...).
			'backoff_reason'    => (string) ( $runtime['backoff_reason'] ?? '' ),
			// How this request reached Redis: mode, the server it writes to,
			// the replica it read from, and whether over TLS. (#938)
			'topology'          => isset( $runtime['topology'] ) && is_array( $runtime['topology'] ) ? $runtime['topology'] : null,
			// WP_REDIS_DISABLED or XSPEED_OC_DISABLED when one is set.
			'disabled_by'       => self::disabled_by(),
			// When the drop-in next tries a backend that failed, 0 if it is not waiting.
			'backoff_until'     => (int) ( $runtime['backoff_until'] ?? 0 ),
			// The last write Redis refused, from any request. (#977)
			'write_refused'     => self::last_write_refusal(),
			// Another plugin's drop-in, or none, where xSpeed's was installed. (#934)
			'replaced'          => self::replaced_dropin( $has_drop_in, $label ),
			// Extension files the running drop-in loaded, refused or skipped,
			// and the last one any request could not load. (#980)
			'extensions'        => isset( $oc ) && is_a( $oc, 'XSpeed_Object_Cache' ) && method_exists( $oc, 'extensions' ) ? (array) $oc->extensions() : array(),
			'extension_failure' => $has_drop_in && file_exists( Object_Cache_Extensions::path() ) ? Object_Cache_Extensions::status()['last_failure'] : null,
			// Which keys of a WP_REDIS_CONFIG array a switch carries over,
			// and the server and prefix it will use.
			'redis_config'      => $with_owner && ! self::is_our_dropin_present() ? Object_Cache_Takeover::config_summary() : null,
		);
	}

	/** Option set while xSpeed's drop-in is meant to be installed. */
	public const INSTALLED_OPTION = 'xspeed_oc_installed';

	/** Option row the drop-in writes when Redis refuses a write. */
	public const REFUSAL_OPTION = 'xspeed_oc_write_refused';

	/**
	 * The constant that switches the persistent backend off, or ''. The
	 * drop-in has its own copy, xspeed_oc_disabled_by(), because it loads
	 * before this class.
	 */
	public static function disabled_by(): string {
		foreach ( array( 'XSPEED_OC_DISABLED', 'WP_REDIS_DISABLED' ) as $const ) {
			if ( defined( $const ) && constant( $const ) ) {
				return $const;
			}
		}
		return '';
	}

	/**
	 * The last write Redis refused, when it was in the last day.
	 *
	 * Read with SQL because the drop-in writes the row past the object
	 * cache, which may hold an older copy.
	 *
	 * Hidden once it names another server than the one the settings point
	 * at, and removed by clear_write_refusal() after a connection test
	 * passes or a connection is saved. (#1071)
	 *
	 * @return array{reason:string,at:int,server:string}|null
	 */
	public static function last_write_refusal(): ?array {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return null;
		}
		$table = ( isset( $wpdb->base_prefix ) && '' !== (string) $wpdb->base_prefix ? $wpdb->base_prefix : ( $wpdb->prefix ?? 'wp_' ) ) . 'options';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is derived from $wpdb; the options API would read the cache.
		$raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s LIMIT 1", self::REFUSAL_OPTION ) );
		$row   = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $row ) || empty( $row['reason'] ) || (int) ( $row['at'] ?? 0 ) < time() - DAY_IN_SECONDS ) {
			return null;
		}
		$server = (string) ( $row['server'] ?? '' );
		$now    = self::configured_server();
		if ( '' !== $server && '' !== $now && $server !== $now ) {
			return null;
		}
		return array(
			'reason' => (string) $row['reason'],
			'at'     => (int) $row['at'],
			'server' => $server,
		);
	}

	/**
	 * host:port of the one Redis server the settings name, or '' for a
	 * socket, Memcached, or a topology whose primary is found at run time.
	 */
	private static function configured_server(): string {
		return self::server_of( class_exists( Settings_Manager::class ) ? (array) Settings_Manager::get( 'object-cache' ) : array() );
	}

	/** host:port of the one Redis server $opts name, or '' (see configured_server()). */
	private static function server_of( array $opts ): string {
		if ( 'redis' !== (string) ( $opts['backend'] ?? 'redis' ) || 'standalone' !== self::topology( $opts ) ) {
			return '';
		}
		$host = self::without_userinfo( self::str( $opts, 'redis_host', '127.0.0.1' ) );
		if ( '' !== Redis_Client::socket_path( $host ) ) {
			return '';
		}
		return $host . ':' . self::int( $opts, 'redis_port', 6379 );
	}

	/**
	 * Forget the last refused write: a connection test that stored and read
	 * back its probe, or a saved connection, says Redis takes writes now.
	 * Deleted with SQL, like it is read, past an object cache that may be
	 * the one that refused. (#1071)
	 */
	public static function clear_write_refusal(): void {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return;
		}
		$table = ( isset( $wpdb->base_prefix ) && '' !== (string) $wpdb->base_prefix ? $wpdb->base_prefix : ( $wpdb->prefix ?? 'wp_' ) ) . 'options';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is derived from $wpdb; the options API would go through the cache that refused.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE option_name = %s", self::REFUSAL_OPTION ) );
	}

	/**
	 * Whether xSpeed's drop-in was replaced or removed behind its back.
	 *
	 * Another plugin can copy its own object-cache.php over ours, for example
	 * when it is reactivated. The file header is all this reads, so it is
	 * cheap enough for every admin load.
	 *
	 * @param bool   $has_drop_in Whether wp-content/object-cache.php exists.
	 * @param string $label       Its Plugin Name header, or a best guess.
	 * @return array{state:string,label:string}|null Null while ours is in place.
	 */
	private static function replaced_dropin( bool $has_drop_in, string $label ): ?array {
		if ( ! get_option( self::INSTALLED_OPTION ) ) {
			return null;
		}
		if ( ! $has_drop_in ) {
			return array(
				'state' => 'missing',
				'label' => '',
			);
		}
		if ( self::is_our_dropin_present() ) {
			return null;
		}
		$owner = Object_Cache_Takeover::owner();
		return array(
			'state' => 'replaced',
			'label' => '' !== (string) ( $owner['label'] ?? '' ) ? (string) $owner['label'] : $label,
		);
	}

	/**
	 * Label of the plugin xSpeed switched from, while ours is installed.
	 *
	 * @return array{label:string}|null
	 */
	private static function previous_owner(): ?array {
		if ( ! self::is_our_dropin_present() ) {
			return null;
		}
		$record = Object_Cache_Takeover::record();
		if ( null === $record ) {
			return null;
		}
		// A 1.4.x switch turned the plugin's object cache setting off, and
		// xSpeed does not turn it back on, so the panel says where instead.
		$where = Object_Cache_Takeover::legacy_setting_location( $record );
		return '' === $where ? array( 'label' => $record['label'] ) : array( 'label' => $record['label'], 'turn_on_at' => $where );
	}

	/**
	 * Our wp-config block (or sidecar) says xSpeed's object cache is on, but
	 * the drop-in in wp-content is someone else's.
	 */
	public static function dropin_replaced(): bool {
		if ( ! defined( 'XSPEED_OC_BACKEND' ) && ! file_exists( self::sidecar_path() ) ) {
			return false;
		}
		return self::foreign_dropin_present();
	}

	/**
	 * Why enable() must not run on the settings it has: WP_REDIS_CONFIG
	 * describes a setup xSpeed cannot run, and the site has not pointed
	 * xSpeed at a Redis server of its own. Enabling anyway would connect to
	 * 127.0.0.1:6379 and report success while the real server sits unused.
	 *
	 * @return string The refusal, or ''.
	 */
	public static function config_refusal(): string {
		$refusal = Redis_Config_Import::refusal();
		if ( '' === $refusal || ! class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ) {
			return '';
		}
		$module = Module_Registry::get( 'object-cache' );
		$schema = $module ? $module->settings_schema() : array();
		if ( isset( $schema['redis_host'] ) && null !== Settings_Manager::effective_constant( 'object-cache', 'redis_host', $schema['redis_host'] ) ) {
			return '';
		}
		$stored = get_option( Settings_Manager::OPTION_PREFIX . 'object-cache', array() );
		return is_array( $stored ) && array_key_exists( 'redis_host', $stored ) ? '' : $refusal;
	}

	/** A drop-in that is not ours sits in wp-content. */
	private static function foreign_dropin_present(): bool {
		$dropin = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/object-cache.php' : '';
		return '' !== $dropin && ( file_exists( $dropin ) || is_link( $dropin ) ) && ! self::is_our_dropin_present();
	}

	/** Our drop-in is the object cache this request is running on. */
	private static function our_dropin_is_live(): bool {
		return isset( $GLOBALS['wp_object_cache'] ) && $GLOBALS['wp_object_cache'] instanceof \XSpeed_Object_Cache;
	}

	/**
	 * Open a Redis_Client from the object-cache settings, authenticated and
	 * on the configured database.
	 *
	 * @param array $opts Settings array.
	 * @return Redis_Client|null Null when it cannot connect or authenticate.
	 */
	private static function redis_connect( array $opts, ?string &$error = null ): ?Redis_Client {
		$error  = '';
		$target = self::redis_target( $opts, $error );
		if ( null === $target ) {
			return null;
		}
		$client = new Redis_Client(
			$target['host'],
			$target['port'],
			(float) ( $opts['connection_timeout'] ?? 1 ),
			false,
			(float) self::int( $opts, 'read_timeout', 1 ),
			$target['tls']
		);
		if ( ! $client->connect() ) {
			$error = $client->connect_error();
			return null;
		}
		$user = self::str( $opts, 'redis_user', '' );
		$pass = self::str( $opts, 'redis_password', '' );
		if ( ( '' !== $pass || '' !== $user ) && false === $client->auth( $pass, $user ) ) {
			$client->close();
			return null;
		}
		$db = self::int( $opts, 'redis_database', 0 );
		if ( $db > 0 && false === $client->select( $db ) ) {
			$client->close();
			return null;
		}
		return $client;
	}

	/**
	 * The Redis server the drop-in writes to for these settings, and the
	 * SSL context when it uses TLS. The same Redis_Topology rules as the
	 * drop-in: the configured host, the replication primary, the primary a
	 * sentinel names, or the cluster node that owns the site's slot.
	 *
	 * @param array       $opts  Settings array.
	 * @param string|null $error Set to why no server was found.
	 * @return array{host:string,port:int,tls:?array,mode:string,where:string}|null
	 */
	public static function redis_target( array $opts, ?string &$error = null ): ?array {
		$error   = '';
		$host    = self::str( $opts, 'redis_host', '127.0.0.1' );
		$port    = self::int( $opts, 'redis_port', 6379 );
		$mode    = self::topology( $opts );
		$servers = self::str( $opts, 'redis_servers', '' );
		$tls     = null;
		if ( Redis_Topology::is_tls( self::str( $opts, 'redis_scheme', 'tcp' ), $host ) || ( 'standalone' !== $mode && 1 === preg_match( '#(tls|rediss|ssl)://#i', $servers ) ) ) {
			$tls  = Redis_Topology::tls_context(
				! array_key_exists( 'redis_tls_verify', $opts ) || ! empty( $opts['redis_tls_verify'] ),
				self::str( $opts, 'redis_tls_ca', '' ),
				self::str( $opts, 'redis_tls_cert', '' ),
				self::str( $opts, 'redis_tls_key', '' ),
				defined( 'WP_REDIS_SSL_CONTEXT' ) ? constant( 'WP_REDIS_SSL_CONTEXT' ) : null
			);
			$host = Redis_Topology::bare_host( $host );
		}
		$out = array(
			'host'  => $host,
			'port'  => $port,
			'tls'   => $tls,
			'mode'  => $mode,
			'where' => '',
		);
		if ( 'replication' === $mode ) {
			$split       = Redis_Topology::split_replication(
				Redis_Topology::parse_servers( $servers, 6379 ),
				array(
					'host' => $host,
					'port' => $port,
					'tls'  => false,
					'role' => 'primary',
				)
			);
			$out['host'] = $split['primary']['host'];
			$out['port'] = $split['primary']['port'];
		} elseif ( 'sentinel' === $mode || 'cluster' === $mode ) {
			$sentinel = 'sentinel' === $mode;
			$nodes    = Redis_Topology::parse_servers( $servers, $sentinel ? 26379 : 6379 );
			if ( ! $sentinel && empty( $nodes ) ) {
				$nodes = Redis_Topology::parse_servers( array( $host . ':' . $port ), 6379 );
			}
			$service = '' !== self::str( $opts, 'redis_sentinel_service', '' ) ? self::str( $opts, 'redis_sentinel_service', '' ) : 'mymaster';
			$slot    = Redis_Topology::slot( self::key_salt( $opts ) );
			$found   = null;
			foreach ( $nodes as $node ) {
				$client = new Redis_Client( $node['host'], $node['port'], (float) ( $opts['connection_timeout'] ?? 1 ), false, (float) self::int( $opts, 'read_timeout', 1 ), $tls );
				if ( ! $client->connect() ) {
					$error = $client->connect_error();
					continue;
				}
				if ( $sentinel ) {
					$found = Redis_Topology::sentinel_reply( $client->raw( array( 'SENTINEL', 'get-master-addr-by-name', $service ) ) );
					// A sentinel with requirepass: send the Redis login, or
					// the password alone, as the drop-in does. (#1130)
					$user = self::str( $opts, 'redis_user', '' );
					$pass = self::str( $opts, 'redis_password', '' );
					if ( null === $found && '' !== $pass && ( false !== $client->auth( $pass, $user ) || ( '' !== $user && false !== $client->auth( $pass, '' ) ) ) ) {
						$found = Redis_Topology::sentinel_reply( $client->raw( array( 'SENTINEL', 'get-master-addr-by-name', $service ) ) );
					}
				} else {
					$user = self::str( $opts, 'redis_user', '' );
					$pass = self::str( $opts, 'redis_password', '' );
					if ( ( '' === $user && '' === $pass ) || false !== $client->auth( $pass, $user ) ) {
						$found = Redis_Topology::slot_owner( $client->raw( array( 'CLUSTER', 'SLOTS' ) ), $slot, $node['host'] );
					}
				}
				if ( null === $found && '' !== $client->last_error() ) {
					$error = $client->last_error();
				}
				$client->close();
				if ( null !== $found ) {
					break;
				}
			}
			if ( null === $found ) {
				if ( empty( $nodes ) ) {
					$error = 'No sentinels are configured.';
				}
				return null;
			}
			$out['host']  = $found['host'];
			$out['port']  = $found['port'];
			$out['where'] = $sentinel ? sprintf( 'Sentinel service %s', $service ) : sprintf( 'cluster slot %d', $slot );
		}
		return $out;
	}

	/** The topology the settings name: standalone, replication, sentinel or cluster. */
	public static function topology( array $opts ): string {
		$mode = (string) ( $opts['redis_topology'] ?? 'standalone' );
		return in_array( $mode, Redis_Topology::MODES, true ) ? $mode : 'standalone';
	}

	/**
	 * The salt the drop-in puts at the start of its Redis keys. On a cluster
	 * it is a hash tag (see Redis_Topology::cluster_salt()); the salt written
	 * into wp-config.php stays as it is.
	 */
	public static function key_salt( array $opts ): string {
		$salt = self::effective_salt( $opts );
		return '' !== $salt && 'cluster' === self::topology( $opts ) ? Redis_Topology::cluster_salt( $salt ) : $salt;
	}

	/**
	 * key_salt() for legacy_salt(): where the long keys of before #1181 and
	 * their counter sit.
	 */
	public static function legacy_key_salt( array $opts ): string {
		$salt = self::legacy_salt( $opts );
		return '' !== $salt && 'cluster' === self::topology( $opts ) ? Redis_Topology::cluster_salt( $salt ) : $salt;
	}

	/**
	 * The salts this site's Redis keys were written under before the
	 * derived salt was shortened (#1181), apart from key_salt(): the legacy
	 * salt, and the old derived salt while the short derived one is in use
	 * (the line written may have moved to the short one since). Empty when
	 * the salt was never derived.
	 *
	 * @param array $opts Settings array.
	 * @return string[]
	 */
	public static function old_key_salts( array $opts ): array {
		$salt = self::key_salt( $opts );
		$old  = array( self::legacy_key_salt( $opts ) );
		if ( self::shortens( $opts ) && self::derive_salt() === $salt ) {
			$old[] = self::legacy_derived_salt();
		}
		return array_values( array_diff( array_unique( array_filter( $old, 'strlen' ) ), array( $salt ) ) );
	}

	/**
	 * A Redis_Client on the configured server and database, for callers
	 * outside this class (the switch summary and clean-up). Close it after.
	 *
	 * @param array $opts Settings array.
	 * @return Redis_Client|null
	 */
	public static function open_redis( array $opts ): ?Redis_Client {
		return self::redis_connect( $opts );
	}

	/** $salt escaped for a SCAN MATCH pattern. */
	private static function glob_literal( string $salt ): string {
		return str_replace(
			array( '\\', '*', '?', '[', ']' ),
			array( '\\\\', '\\*', '\\?', '\\[', '\\]' ),
			$salt
		);
	}

	/**
	 * What follows a neighbouring salt in its keys, after its `:`: a value
	 * key (`{G}{blog}.{group}:`, `g{n}:{blog}:{group}:`), a counter (`gen`,
	 * `generation`) or a stats key (`stats:{bucket}`). A salt may itself
	 * contain `:` and `.`, so a neighbour such as `{salt}:B.shop`,
	 * `{salt}:A1.y` or `{salt}:g5:3:x` writes keys that start with a head
	 * of `{salt}` (`{salt}:B.shop:A.posts:1`, `{salt}:B.shop:gen`); ending
	 * the head in a `.` does not prevent that. So after every head a key is
	 * this salt's only when no later `:` starts one of these (#1182).
	 *
	 * This class only clears keys no request reads any more: Disable,
	 * enable over old keys, a server move, the fallback of a refused
	 * counter move (purge_namespace(), which deletes the counters) and the
	 * reclaim of retired generations. So a key of this salt kept for
	 * holding such a run (`x:A.b:c`, `:gen` or `:stats:h1` at the end) costs
	 * memory until its TTL or a database flush, never a wrong value:
	 * purge_namespace() raises the generation floor past every short key it
	 * keeps, so the next counter starts above it. The drop-in's flushes of
	 * keys still in use (flush_group(), flush_blog(), the current
	 * generation in redis_flush_by_delete()) take no lookahead: they delete
	 * every key of this salt, and a neighbour whose salt starts with the
	 * head gets a miss. The flat 1.4.4 keys (`{n}:`) and the QA build's
	 * before #813 are not looked for: no current drop-in writes them, and
	 * `:{digits}:` is common in keys. The drop-in has the same constants.
	 */
	private const NEIGHBOUR_TAIL = '(?:[A-Z]+(?:[1-9][0-9]*)?\.[^:]*:|g[0-9]+:[0-9]+:[^:]*:|stats:[^:]*\z|gen\z|generation\z)';

	/** NEIGHBOUR_TAIL as a lookahead after a head that ends in `:`, whose colon a neighbour's key may share. */
	private const NEIGHBOUR = '(?!(?s:.*:)?' . self::NEIGHBOUR_TAIL . ')';

	/** NEIGHBOUR_TAIL as a lookahead after a head that ends in `.`. */
	private const NEIGHBOUR_DOT = '(?!(?s:.*):' . self::NEIGHBOUR_TAIL . ')';

	/**
	 * The current value keys, `{salt}:{G}{blog}.`, with `{G}` captured. The
	 * `.` ends the head, so no group name, capitals included, can be read
	 * as part of it; NEIGHBOUR_DOT keeps out a salt that starts with it.
	 */
	private static function short_key_regex( string $salt ): string {
		return '/\A' . preg_quote( $salt, '/' ) . ':([A-Z]+)(?:[1-9][0-9]*)?\.' . self::NEIGHBOUR_DOT . '/';
	}

	/**
	 * The stats keys, `{salt}:stats:{bucket}`. A bucket never holds a `:`,
	 * so a neighbouring salt such as `{salt}:stats:x` keeps its keys.
	 */
	private static function stats_regex( string $salt ): string {
		return '/\A' . preg_quote( $salt . self::STATS_INFIX, '/' ) . '[^:]*\z/';
	}

	/** The value keys before #1181, `{salt}:g{n}:{blog}:`, with `{n}` captured. */
	private static function long_key_regex( string $salt ): string {
		return '/\A' . preg_quote( $salt, '/' ) . ':g([0-9]+):[0-9]+:' . self::NEIGHBOUR . '/';
	}

	/**
	 * The generation a short key's letters stand for: the inverse of the
	 * drop-in's `XSpeed_Object_Cache::gen_token()` (A = 1, Z = 26, AA = 27).
	 */
	public static function token_generation( string $token ): int {
		$gen = 0;
		$len = strlen( $token );
		for ( $i = 0; $i < $len; $i++ ) {
			$gen = $gen * 26 + ( ord( $token[ $i ] ) - 64 );
		}
		return $gen;
	}

	/**
	 * Regex for every Redis key this site's drop-in has ever written: the
	 * `{salt}:{G}{blog}.` value keys and `{salt}:gen` counter of now, the
	 * `{salt}:g{n}:{blog}:` keys and `{salt}:generation` counter before
	 * #1181, the flat `{salt}:{blog}:` keys of 1.4.4 and earlier, and the
	 * `{salt}|g{n}:` keys and `{salt}.xspeed-oc-gen` counter of the build QA
	 * tested before #813. The lookaheads keep a neighbouring salt such as
	 * `{salt}:3`, `{salt}:g5:3` or `{salt}:B.shop` out of the match
	 * (NEIGHBOUR, NEIGHBOUR_DOT).
	 */
	private static function namespace_filter( string $salt, bool $legacy_only = false ): string {
		if ( $legacy_only ) {
			return '/\A' . preg_quote( $salt, '/' ) . '(?::[0-9]+:' . self::NEIGHBOUR . '|\|g[0-9]+:[0-9]+:|\.xspeed-oc-gen\z)/';
		}
		return '/\A' . preg_quote( $salt, '/' ) . '(?::[A-Z]+(?:[1-9][0-9]*)?\.' . self::NEIGHBOUR_DOT . '|:g[0-9]+:[0-9]+:' . self::NEIGHBOUR . '|:[0-9]+:' . self::NEIGHBOUR . '|\|g[0-9]+:[0-9]+:|\.xspeed-oc-gen\z|' . preg_quote( self::REDIS_COUNTER_SUFFIX, '/' ) . '\z|' . preg_quote( self::LEGACY_COUNTER_SUFFIX, '/' ) . '\z)/';
	}

	/**
	 * Whether a Redis key is one this site's drop-in wrote under $salt, by
	 * the test purge_namespace() and the reclaim use: any generation and
	 * layout, the counters and the stats. False for a key of a
	 * neighbouring salt that starts with one of this salt's heads
	 * (`{salt}:B.shop`), and for a key of ours named like one, which the
	 * clean-up keeps too (NEIGHBOUR_TAIL). For code that reports on this
	 * site's keys, so it counts what the clean-up deletes and nothing else.
	 *
	 * @param string $key  Redis key.
	 * @param string $salt key_salt(), or one of old_key_salts().
	 * @return bool
	 */
	public static function owns_key( string $key, string $salt ): bool {
		return '' !== $salt && ( 1 === preg_match( self::namespace_filter( $salt ), $key ) || 1 === preg_match( self::stats_regex( $salt ), $key ) );
	}

	/**
	 * Delete this site's Redis keys in every generation and layout,
	 * counters included. Used when the drop-in is not loaded, and on
	 * disable, when a flush that only moves the counter would leave the
	 * values behind.
	 * Memcached has no key enumeration; its namespace generation covers it.
	 *
	 * @param array $opts Settings array.
	 * @param bool  $legacy_only Delete only old layouts, if their counter exists.
	 * @return int Keys deleted, or -1 on failure.
	 */
	public static function purge_namespace( array $opts, bool $legacy_only = false ): int {
		if ( 'redis' !== (string) ( $opts['backend'] ?? 'redis' ) ) {
			return -1;
		}
		$salt = self::key_salt( $opts );
		if ( '' === $salt ) {
			return -1;
		}
		$client = self::redis_connect( $opts );
		if ( null === $client ) {
			return -1;
		}
		// The salts of before the derived salt was shortened too, with
		// their stats, which nothing reads any more.
		$total = 0;
		$top   = 0;
		foreach ( array_merge( array( $salt ), self::old_key_salts( $opts ) ) as $i => $ns ) {
			if ( $legacy_only ) {
				$exists = $client->exists( $ns . '.xspeed-oc-gen' );
				if ( 0 === $exists ) {
					continue;
				}
				if ( 1 !== $exists ) {
					$client->close();
					return -1;
				}
			}
			$filter = self::namespace_filter( $ns, $legacy_only );
			if ( 0 < $i && ! $legacy_only ) {
				$filter = '/(?:' . substr( $filter, 1, -1 ) . '|' . substr( self::stats_regex( $ns ), 1, -1 ) . ')/';
			}
			// A short key of this salt that NEIGHBOUR_DOT keeps is a
			// neighbour's or one of ours with an odd name; either way the
			// floor is raised past its generation, so a counter seeded after
			// this purge (which deletes ours) never reads it (#1182).
			$head   = 0 === $i && ! $legacy_only ? '/\A' . preg_quote( $ns, '/' ) . ':([A-Z]+)(?:[1-9][0-9]*)?\./' : '';
			$cursor = '0';
			do {
				$step = $client->scan_step( $cursor, self::glob_literal( $ns ) . '*', 500 );
				if ( false === $step ) {
					$client->close();
					return -1;
				}
				list( $cursor, $keys ) = $step;
				$dead                  = array();
				foreach ( $keys as $key ) {
					$key = (string) $key;
					if ( 1 === preg_match( $filter, $key ) ) {
						$dead[] = $key;
					} elseif ( '' !== $head && 1 === preg_match( $head, $key, $m ) ) {
						$top = max( $top, self::token_generation( $m[1] ) );
					}
				}
				if ( array() !== $dead ) {
					$deleted = $client->unlink( $dead );
					if ( false === $deleted ) {
						$client->close();
						return -1;
					}
					$total += $deleted;
				}
			} while ( '0' !== $cursor );
		}
		$client->close();
		if ( $top > 0 ) {
			self::write_generation_floor( $top );
		}
		return $total;
	}

	/**
	 * Empty the namespace again after shutdown writes. A flush through the
	 * drop-in only moves the generation counter, which would leave every
	 * value in Redis after the drop-in is gone, so this deletes them.
	 */
	public static function purge_live_namespace(): bool {
		$flushed = self::flush();
		if ( ! class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ) {
			return $flushed;
		}
		$opts = (array) Settings_Manager::get( 'object-cache' );
		if ( 'redis' !== (string) ( $opts['backend'] ?? 'redis' ) ) {
			return $flushed;
		}
		return self::purge_namespace( $opts ) >= 0;
	}

	/** What follows the salt in the drop-in's stats keys, `{salt}:stats:{bucket}`. */
	public const STATS_INFIX = ':stats:';

	/** Suffix of the drop-in's Redis generation counter, `{salt}:gen`. */
	public const REDIS_COUNTER_SUFFIX = ':gen';

	/** Suffix of the counter of the long keys before #1181, `{salt}:generation`. */
	public const LEGACY_COUNTER_SUFFIX = ':generation';

	/** Option holding the Redis generation floor (the drop-in's REDIS_FLOOR_OPTION). */
	public const FLOOR_OPTION = 'xspeed_oc_gen';

	/** Option the Redis floor was kept in before #1181; Memcached still uses it. */
	public const LEGACY_FLOOR_OPTION = 'xspeed_oc_generation';

	/** Option holding the reclaim state shown by `wp xspeed objcache status`. */
	public const RECLAIM_OPTION = 'xspeed_oc_reclaim';

	/** Cron hook the drop-in schedules after a Redis flush. */
	public const RECLAIM_HOOK = 'xspeed_oc_reclaim';

	/** Option holding the times at which the post-upgrade bumps are due. */
	public const DRAIN_OPTION = 'xspeed_oc_generation_drain';

	/** Cron hook that runs the post-upgrade bumps. */
	public const DRAIN_HOOK = 'xspeed_oc_generation_drain';

	/** The drop-in's maxttl when none is set: no cap (#935). */
	public const DEFAULT_MAXTTL = 0;

	/** Reclaim attempts before the state is marked failed. */
	private const RECLAIM_MAX_ATTEMPTS = 3;

	/**
	 * Move the Redis generation counter forward from outside the drop-in.
	 *
	 * Runs before a changed drop-in replaces ours, and again once requests
	 * that loaded the old file have finished. Values written by either file
	 * before the bump become unreachable, so a request still running the old
	 * code cannot leave behind a value the new code would serve.
	 *
	 * Both counters move: `{salt}:gen`, and `{salt}:generation` of the long
	 * keys before #1181, under the salt of that time (legacy_salt()), which
	 * a request still running a drop-in from before #1181 follows. A missing counter needs nothing: the next request
	 * that uses it seeds a new one above every generation a flush retired. A
	 * successful bump queues the reclaim of what it retired, the old file's
	 * keys included. When Redis refuses an increment, the site's keys are
	 * deleted instead.
	 *
	 * @param array|null $opts Settings array; the saved settings when null.
	 * @return bool False when neither the bump nor the delete worked.
	 */
	public static function advance_generation( ?array $opts = null ): bool {
		$opts = $opts ?? self::settings();
		if ( 'redis' !== (string) ( $opts['backend'] ?? 'redis' ) ) {
			return true;
		}
		$salt = self::key_salt( $opts );
		if ( '' === $salt ) {
			return true;
		}
		$client = self::redis_connect( $opts );
		if ( null === $client ) {
			return false;
		}
		$moved   = false;
		$refused = false;
		$long = self::legacy_key_salt( $opts );
		foreach ( array( self::REDIS_COUNTER_SUFFIX, self::LEGACY_COUNTER_SUFFIX ) as $suffix ) {
			$key    = ( self::LEGACY_COUNTER_SUFFIX === $suffix ? $long : $salt ) . $suffix;
			$exists = $client->exists( $key );
			if ( 0 === $exists ) {
				continue;
			}
			$new = 1 === $exists ? $client->incrBy( $key, 1 ) : false;
			if ( ! is_int( $new ) || $new <= 1 ) {
				$refused = true;
				break;
			}
			if ( self::REDIS_COUNTER_SUFFIX === $suffix ) {
				self::write_generation_floor( $new );
			}
			$moved = true;
		}
		$client->close();
		if ( $refused ) {
			return self::purge_namespace( $opts ) >= 0;
		}
		if ( $moved ) {
			// The generation just retired holds whatever was cached since the
			// last bump, and nothing else will delete it.
			self::schedule_reclaim( 30 );
		}
		return true;
	}

	/**
	 * Raise the generation floor the drop-in reads, never lower it. Written
	 * with SQL because the options API would go through the object cache,
	 * and the drop-in reads this row from the database for the same reason.
	 * Autoloaded, as the drop-in writes it: the alloptions query then brings
	 * it after Redis lost the counter.
	 */
	private static function write_generation_floor( int $generation ): void {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return;
		}
		$table = ( isset( $wpdb->base_prefix ) && '' !== (string) $wpdb->base_prefix ? $wpdb->base_prefix : ( $wpdb->prefix ?? 'wp_' ) ) . 'options';
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the options API would route through the object cache.
			$wpdb->prepare(
				"INSERT INTO {$table} (option_name, option_value, autoload)
				 VALUES (%s, %s, 'yes')
				 ON DUPLICATE KEY UPDATE autoload = 'yes', option_value = IF( CAST( option_value AS UNSIGNED ) < CAST( VALUES(option_value) AS UNSIGNED ), VALUES(option_value), option_value )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is derived from $wpdb.
				self::FLOOR_OPTION,
				(string) $generation
			)
		);
	}

	/**
	 * Queue the bumps that follow a drop-in replacement: one a minute later
	 * for ordinary requests that loaded the old file, one after fifteen
	 * minutes for cron and CLI runs. Held in an option as well as cron, so
	 * a site with WP-Cron off still runs them on an admin page load.
	 */
	public static function schedule_generation_drain(): void {
		$now = time();
		update_option( self::DRAIN_OPTION, array( $now + MINUTE_IN_SECONDS, $now + 15 * MINUTE_IN_SECONDS ), false );
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( $now + MINUTE_IN_SECONDS + 5, self::DRAIN_HOOK );
			wp_schedule_single_event( $now + 15 * MINUTE_IN_SECONDS + 5, self::DRAIN_HOOK );
		}
	}

	/**
	 * Run the post-upgrade bumps that are due. A bump that fails stays
	 * queued for the next admin load or cron run.
	 */
	public static function run_generation_drain(): void {
		$due = get_option( self::DRAIN_OPTION, array() );
		if ( ! is_array( $due ) || empty( $due ) || ! self::is_our_dropin_present() ) {
			return;
		}
		$now     = time();
		$pending = array();
		$ran     = false;
		foreach ( $due as $at ) {
			if ( (int) $at > $now ) {
				$pending[] = (int) $at;
				continue;
			}
			if ( $ran ) {
				continue; // Overdue bumps collapse into one.
			}
			if ( ! self::advance_generation() ) {
				$pending[] = (int) $at;
			}
			$ran = true;
		}
		if ( empty( $pending ) ) {
			delete_option( self::DRAIN_OPTION );
		} else {
			update_option( self::DRAIN_OPTION, $pending, false );
		}
	}

	/** The running drop-in configuration, or saved settings before it loads. */
	private static function settings(): array {
		$opts = class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ? (array) Settings_Manager::get( 'object-cache' ) : array();
		// Pending panel overrides can differ from the file already loaded.
		// Bumps and reclaim must use the namespace that request is serving.
		if ( function_exists( 'xspeed_oc_config' ) ) {
			foreach ( array(
				'backend'  => array( 'backend', 'redis' ),
				'host'     => array( 'redis_host', '127.0.0.1' ),
				'port'     => array( 'redis_port', 6379 ),
				'user'     => array( 'redis_user', '' ),
				'password' => array( 'redis_password', '' ),
				'database' => array( 'redis_database', 0 ),
				'timeout'  => array( 'connection_timeout', 1 ),
				'read_timeout' => array( 'read_timeout', 1 ),
				'salt'     => array( 'key_prefix', '' ),
			) as $key => $field ) {
				$opts[ $field[0] ] = \xspeed_oc_config( $key, $field[1] );
			}
			if ( function_exists( 'xspeed_oc_salt' ) ) {
				$opts['key_prefix'] = \xspeed_oc_salt();
			}
		}
		return $opts;
	}

	/**
	 * The reclaim state, with defaults filled in.
	 *
	 * @return array{status:string,cursor:string,ns:int,pass_gen:int,pass_legacy:int,deleted:int,attempts:int,error:string,updated:int}
	 */
	public static function reclaim_state(): array {
		$state = get_option( self::RECLAIM_OPTION, array() );
		return array_merge(
			array(
				'status'      => '',
				'cursor'      => '0',
				'ns'          => 0,
				'pass_gen'    => 0,
				'pass_legacy' => 0,
				'deleted'     => 0,
				'attempts'    => 0,
				'error'       => '',
				'updated'     => 0,
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Delete Redis keys from generations a flush retired, a slice at a time.
	 *
	 * A flush only moves the counter, so the old generation's values stay in
	 * Redis until this runs. It SCANs the site's keys and UNLINKs those from
	 * a generation below the current one, plus any key in a layout an
	 * earlier version wrote. Values in the current generation and the
	 * counter are never touched.
	 *
	 * The long keys before #1181 (`{salt}:g{n}:{blog}:`) follow their own
	 * counter, `{salt}:generation`. While it exists every drop-in uses them,
	 * the new one included, so a drop-in from before the update still
	 * running against this Redis sees each flush: long keys below it go,
	 * and every short key, since the short counter is gone meanwhile. Once
	 * the drop-in this request loaded is the new one and the bumps after
	 * its update have run (`DRAIN_OPTION` empty), every long key goes, the
	 * old counter with them, and the old floor row on the pass that ends.
	 * The drop-ins then seed the short counter above its floor. An old
	 * drop-in that runs again after that seeds the old counter again, and
	 * every drop-in follows it once more.
	 *
	 * A slice stops after $budget seconds and schedules the next one. A
	 * failed slice retries a minute later, up to three times, then the
	 * state reads `failed` until the next flush schedules a fresh run. When
	 * a counter moved during a pass, a new pass starts so keys the newer
	 * flush retired are deleted too.
	 *
	 * @param array|null $opts   Settings array; the saved settings when null.
	 * @param float      $budget Seconds one slice may run.
	 * @return array The state after this slice.
	 */
	public static function reclaim( ?array $opts = null, float $budget = 5.0 ): array {
		$opts  = $opts ?? self::settings();
		$state = self::reclaim_state();
		if ( 'running' !== $state['status'] ) {
			$state['attempts'] = 0;
		}
		$salt  = self::key_salt( $opts );
		if ( 'redis' !== (string) ( $opts['backend'] ?? 'redis' ) || '' === $salt ) {
			return self::save_reclaim( array( 'status' => 'skipped', 'cursor' => '0', 'error' => 'not a Redis object cache' ) + $state );
		}
		$client = self::redis_connect( $opts );
		if ( null === $client ) {
			return self::reclaim_failed( $state, 'could not connect to Redis' );
		}
		$lsalt    = self::legacy_key_salt( $opts );
		$spaces   = array_merge( array( $salt ), self::old_key_salts( $opts ) );
		$counter  = $client->get( $salt . self::REDIS_COUNTER_SUFFIX );
		$legacy   = $client->get( $lsalt . self::LEGACY_COUNTER_SUFFIX );
		$retire   = self::long_keys_retired();
		$current  = is_string( $counter ) && ctype_digit( $counter ) ? (int) $counter : null;
		$long_gen = is_string( $legacy ) && ctype_digit( $legacy ) ? (int) $legacy : null;
		if ( null === $current && null === $long_gen && ! $retire ) {
			$client->close();
			// Without a counter there is no current generation to keep, and
			// the next request will seed one above every old generation.
			return self::save_reclaim(
				array(
					'status' => 'skipped',
					'cursor' => '0',
					'error'  => false === $counter ? 'no generation counter' : 'generation counter unreadable',
				) + $state
			);
		}
		if ( 'running' !== $state['status'] || (int) $state['ns'] >= count( $spaces ) ) {
			$state['cursor']      = '0';
			$state['ns']          = 0;
			$state['pass_gen']    = (int) $current;
			$state['pass_legacy'] = (int) $long_gen;
			$state['deleted']     = 0;
		}

		$started = microtime( true );
		$cursor  = (string) $state['cursor'];
		$ns      = (int) $state['ns'];
		$done    = false;
		while ( ! $done ) {
			$space = $spaces[ $ns ];
			$step  = $client->scan_step( $cursor, self::glob_literal( $space ) . '*', 1000 );
			if ( false === $step ) {
				$client->close();
				return self::reclaim_failed( $state, 'SCAN refused: ' . $client->last_error() );
			}
			list( $cursor, $keys ) = $step;
			$dead = array();
			foreach ( $keys as $key ) {
				if ( self::reclaim_dead( (string) $key, $space, $salt, $lsalt, $current, $long_gen, $retire ) ) {
					$dead[] = $key;
				}
			}
			if ( ! empty( $dead ) ) {
				$n = $client->unlink( $dead );
				if ( false === $n ) {
					$client->close();
					return self::reclaim_failed( $state, 'UNLINK refused: ' . $client->last_error() );
				}
				$state['deleted'] += $n;
			}
			if ( '0' === $cursor ) {
				// This salt is done: on to the next one, if any.
				$done = $ns + 1 >= count( $spaces );
				$ns  += $done ? 0 : 1;
			}
			$state['cursor'] = $cursor;
			$state['ns']     = $ns;
			if ( ( microtime( true ) - $started ) >= $budget ) {
				break;
			}
		}

		$state['attempts'] = 0;
		$state['error']    = '';
		if ( ! $done ) {
			$client->close();
			$state['status'] = 'running';
			self::schedule_reclaim( 5 );
			return self::save_reclaim( $state );
		}

		$now     = $client->get( $salt . self::REDIS_COUNTER_SUFFIX );
		$now_old = $client->get( $lsalt . self::LEGACY_COUNTER_SUFFIX );
		$client->close();
		$moved = ( is_string( $now ) && ctype_digit( $now ) && (int) $now !== (int) $state['pass_gen'] )
			|| ( ! $retire && is_string( $now_old ) && ctype_digit( $now_old ) && (int) $now_old !== (int) ( $state['pass_legacy'] ?? 0 ) );
		if ( $moved ) {
			// Flushed again after this pass started: the keys scanned before
			// that flush were still current then, so start over for the
			// keys it retired.
			$state['status']      = 'running';
			$state['cursor']      = '0';
			$state['ns']          = 0;
			$state['pass_gen']    = is_string( $now ) && ctype_digit( $now ) ? (int) $now : 0;
			$state['pass_legacy'] = is_string( $now_old ) && ctype_digit( $now_old ) ? (int) $now_old : 0;
			self::schedule_reclaim( 5 );
			return self::save_reclaim( $state );
		}
		if ( $retire ) {
			// Memcached numbers its generations in this row too, so it goes
			// only on Redis, as the rest of the long layout did.
			delete_option( self::LEGACY_FLOOR_OPTION );
		}
		$state['status'] = 'done';
		return self::save_reclaim( $state );
	}

	/**
	 * Whether the reclaim deletes $key, found under the salt $space.
	 *
	 * Under the current salt: a short key below the current generation,
	 * every short key while the old counter exists (no drop-in reads them
	 * then), a long key below the old counter or once the long keys are
	 * retired, a key in an older layout, and the old counter once retired.
	 *
	 * Under the salt of before #1181, where the derived salt was 14
	 * characters (#1181): its long keys by the same rule, since a drop-in
	 * from before the update may still use them, and its counter and stats
	 * once the long keys are retired. Its short keys and `{salt}:gen`, which
	 * only a build before the short salt wrote, go at once. Under the old
	 * derived salt when it is neither (the line written moved to the short
	 * salt since), everything this site's drop-in ever wrote goes.
	 *
	 * A key of a neighbouring salt never matches: every pattern starts with
	 * the whole salt and the separator after it, and every head is followed
	 * by a lookahead (NEIGHBOUR, NEIGHBOUR_DOT), the short one included,
	 * since a salt such as `{salt}:B.shop` starts with a short head.
	 *
	 * @param string   $key      Redis key.
	 * @param string   $space    Salt it was found under.
	 * @param string   $salt     key_salt().
	 * @param string   $lsalt    legacy_key_salt().
	 * @param int|null $current  `{salt}:gen`, null when missing.
	 * @param int|null $long_gen `{lsalt}:generation`, null when missing.
	 * @param bool     $retire   long_keys_retired().
	 */
	private static function reclaim_dead( string $key, string $space, string $salt, string $lsalt, ?int $current, ?int $long_gen, bool $retire ): bool {
		$old_re = '/\A' . preg_quote( $space, '/' ) . '(?::[0-9]+:' . self::NEIGHBOUR . '|\|g[0-9]+:[0-9]+:|\.xspeed-oc-gen\z)/';
		if ( $space === $salt ) {
			if ( 1 === preg_match( self::short_key_regex( $salt ), $key, $m ) ) {
				// While the old counter exists every drop-in follows it
				// and the short counter is gone, so no short key is live.
				return null === $current ? null !== $long_gen : self::token_generation( $m[1] ) < $current;
			}
			if ( 1 === preg_match( self::long_key_regex( $salt ), $key, $m ) ) {
				return $salt !== $lsalt || $retire || ( null !== $long_gen && (int) $m[1] < $long_gen );
			}
			return 1 === preg_match( $old_re, $key ) || ( $retire && $salt === $lsalt && $salt . self::LEGACY_COUNTER_SUFFIX === $key );
		}
		if ( $space === $lsalt ) {
			if ( 1 === preg_match( self::long_key_regex( $space ), $key, $m ) ) {
				return $retire || ( null !== $long_gen && (int) $m[1] < $long_gen );
			}
			if ( 1 === preg_match( self::short_key_regex( $space ), $key ) || $space . self::REDIS_COUNTER_SUFFIX === $key || 1 === preg_match( $old_re, $key ) ) {
				return true;
			}
			return $retire && ( $space . self::LEGACY_COUNTER_SUFFIX === $key || 1 === preg_match( self::stats_regex( $space ), $key ) );
		}
		return 1 === preg_match( self::namespace_filter( $space ), $key ) || 1 === preg_match( self::stats_regex( $space ), $key );
	}

	/**
	 * Whether no request can still write the long keys of before #1181: the
	 * drop-in this request loaded writes the short ones (it has
	 * LEGACY_COUNTER_SUFFIX), and the bumps queued when it replaced the
	 * old file have run.
	 */
	private static function long_keys_retired(): bool {
		if ( ! class_exists( 'XSpeed_Object_Cache', false ) || ! defined( 'XSpeed_Object_Cache::LEGACY_COUNTER_SUFFIX' ) ) {
			return false;
		}
		$due = get_option( self::DRAIN_OPTION, array() );
		return ! is_array( $due ) || empty( $due );
	}

	/** The reclaim event. An event queued before Object Cache was turned off does nothing. */
	public static function run_reclaim_event(): void {
		if ( self::is_our_dropin_present() ) {
			self::reclaim();
		}
	}

	/** Record a failed slice and schedule the retry, or give up. */
	private static function reclaim_failed( array $state, string $error ): array {
		$state['attempts'] = (int) $state['attempts'] + 1;
		$state['error']    = $error;
		if ( $state['attempts'] >= self::RECLAIM_MAX_ATTEMPTS ) {
			$state['status'] = 'failed';
		} else {
			// Keep the cursor: the retry resumes where this slice stopped.
			$state['status'] = 'running';
			self::schedule_reclaim( MINUTE_IN_SECONDS );
		}
		return self::save_reclaim( $state );
	}

	private static function save_reclaim( array $state ): array {
		$state['updated'] = time();
		update_option( self::RECLAIM_OPTION, $state, false );
		return $state;
	}

	/**
	 * Make sure the reclaim event runs within $delay seconds. An event due
	 * later is moved forward rather than waited for: core refuses a second
	 * one within ten minutes of it, so a flush soon after the upgrade's
	 * five-minute event waited for that one (#935).
	 */
	private static function schedule_reclaim( int $delay ): void {
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$due  = time() + $delay;
		$next = wp_next_scheduled( self::RECLAIM_HOOK );
		if ( false !== $next && $next > $due && true === wp_unschedule_event( $next, self::RECLAIM_HOOK ) ) {
			$next = false;
		}
		if ( false === $next ) {
			wp_schedule_single_event( $due, self::RECLAIM_HOOK );
		}
	}

	/**
	 * Flush whatever cache backend is wired up. Works against any
	 * compliant drop-in OR the WP default in-memory cache.
	 */
	public static function flush(): bool {
		return Cache::flush_object_cache( true );
	}

	/** What the snippet prints in place of a stored Redis password. */
	public const SNIPPET_PASSWORD_PLACEHOLDER = 'your-password';

	/** What the snippet prints in place of a stored Redis username. */
	public const SNIPPET_USER_PLACEHOLDER = 'your-username';

	/**
	 * Render a paste-into-wp-config.php snippet for the chosen backend
	 * using the supplied settings. The constant names match the
	 * conventions of the widely-used Redis Object Cache + W3TC drop-ins
	 * so users with those installed get a working configuration
	 * without any further translation.
	 *
	 * The stored login never appears in it. The snippet reaches REST, the
	 * CLI and the read-only MCP status tool, so a real password here went
	 * to anyone with a read scope and into an assistant's transcript. A
	 * placeholder and a comment ask the admin to type their own. (#1065)
	 */
	public static function render_config_snippet( array $opts ): string {
		$backend = (string) ( $opts['backend'] ?? 'redis' );
		$lines   = array( "/* xSpeed object cache config — paste above the \"That's all, stop editing!\" comment in wp-config.php. */" );

		if ( 'redis' === $backend ) {
			$host    = self::str( $opts, 'redis_host', '127.0.0.1' );
			$port    = self::int( $opts, 'redis_port', 6379 );
			$user    = self::str( $opts, 'redis_user', '' );
			$pass    = self::str( $opts, 'redis_password', '' );
			$db      = self::int( $opts, 'redis_database', 0 );
			$prefix  = self::effective_salt( $opts );
			$timeout = self::int( $opts, 'connection_timeout', 1 );
			$persist = ! empty( $opts['persistent'] );

			// A socket is written the way Redis Object Cache expects one,
			// scheme plus path, so the snippet works with that plugin too.
			// xSpeed's drop-in reads the same pair. (#566)
			// A host may carry a login (user:pass@host) when it came from
			// WP_REDIS_CONFIG or a define. (#1065)
			$host   = self::without_userinfo( $host );
			$socket = Redis_Client::socket_path( $host );
			if ( '' !== $socket ) {
				$lines[] = "define( 'WP_REDIS_SCHEME', 'unix' );";
				$lines[] = "define( 'WP_REDIS_PATH', '" . self::esc( $socket ) . "' );";
			} else {
				$lines[] = "define( 'WP_REDIS_HOST', '" . self::esc( $host ) . "' );";
				$lines[] = "define( 'WP_REDIS_PORT', " . $port . ' );';
			}
			// Emit the ACL username only when set (Redis 6+). The drop-in
			// reads it; an empty user keeps the legacy default-user behavior.
			if ( '' !== $user ) {
				$lines[] = '// Replace your-username with the Redis username your host gave you.';
				$lines[] = "define( 'WP_REDIS_USER', '" . self::SNIPPET_USER_PLACEHOLDER . "' );";
			}
			if ( '' !== $pass ) {
				$lines[] = '// Replace your-password with your Redis password. xSpeed never prints the saved one.';
				$lines[] = "define( 'WP_REDIS_PASSWORD', '" . self::SNIPPET_PASSWORD_PLACEHOLDER . "' );";
			}
			$lines[] = "define( 'WP_REDIS_DATABASE', " . $db . ' );';
			$lines[] = "define( 'WP_CACHE_KEY_SALT', '" . self::esc( $prefix ) . "' );";
			$lines[] = "define( 'WP_REDIS_TIMEOUT', " . $timeout . ' );';
			$lines[] = "define( 'WP_REDIS_READ_TIMEOUT', " . self::int( $opts, 'read_timeout', 1 ) . ' );';
			$lines[] = "define( 'WP_REDIS_PERSISTENT', " . ( $persist ? 'true' : 'false' ) . ' );';
		} elseif ( 'memcached' === $backend ) {
			$host    = self::without_userinfo( self::str( $opts, 'memcached_host', '127.0.0.1' ) );
			$port    = self::int( $opts, 'memcached_port', 11211 );
			$prefix  = self::effective_salt( $opts );
			$lines[] = "global \$memcached_servers;";
			$lines[] = "\$memcached_servers = array( array( '" . self::esc( $host ) . "', " . $port . ' ) );';
			$lines[] = "define( 'WP_CACHE_KEY_SALT', '" . self::esc( $prefix ) . "' );";
		} else {
			$lines[] = '// No snippet for backend: ' . $backend;
		}

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * A host or server address with any login taken out: the `user:pass@`
	 * before the host, and a `password=` or `username=` query value.
	 *
	 * @param string $address Host, socket path or server URL.
	 */
	public static function without_userinfo( string $address ): string {
		$address = (string) preg_replace( '#^((?:[a-z][a-z0-9+.-]*://)?)[^/@\s]*@#i', '$1', $address );
		return (string) preg_replace( '/([?&](?:password|pass|auth|username|user)=)[^&\s]*/i', '$1' . str_repeat( "\u{2022}", 8 ), $address );
	}

	/**
	 * Identifier embedded in our drop-in so we can recognise (and safely
	 * overwrite / remove) only files we installed.
	 */
	private const DROPIN_TAG = 'XSPEED_OBJECT_CACHE_DROPIN';

	/** Markers wrapping the constants we write into wp-config.php. */
	private const CONFIG_BEGIN = '/* BEGIN xSpeed Object Cache */';
	private const CONFIG_END   = '/* END xSpeed Object Cache */';

	/**
	 * True when wp-content/object-cache.php exists AND is ours (carries the
	 * drop-in tag). Lets callers decide whether a re-sync applies without
	 * exposing the tag itself.
	 */
	public static function is_our_dropin_present(): bool {
		$target = WP_CONTENT_DIR . '/object-cache.php';
		if ( ! file_exists( $target ) ) {
			return false;
		}
		$contents = file_get_contents( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- read-only ours-check; WP_Filesystem may not be initialized this early.
		return is_string( $contents ) && false !== strpos( $contents, self::DROPIN_TAG );
	}

	/** Content identity includes changes made without a plugin version bump. */
	public static function dropin_hash( bool $installed = false ): string {
		if ( ! $installed ) {
			$source = self::dropin_source();
			return '' === $source ? '' : self::content_sha256( $source );
		}
		$path = WP_CONTENT_DIR . '/object-cache.php';
		if ( ! is_readable( $path ) ) {
			return '';
		}
		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read-only identity check before WP_Filesystem is initialized.
		return is_string( $contents ) ? self::content_sha256( $contents ) : '';
	}

	/** Object cache group that keeps content_sha256() answers between requests. */
	public const SHA256_GROUP = 'xspeed-sha256';

	/**
	 * hash( 'sha256', $bytes ), remembered under a fast hash of the same bytes.
	 *
	 * Every admin request hashed the drop-in template and the installed
	 * drop-in, about 260 KB each, and the page-cache check hashed the
	 * installed one again: about 5 ms of CPU per wp-admin and admin-ajax
	 * request (#1159). The answer is keyed by the bytes themselves (xxh128
	 * where PHP has it, md5 before PHP 8.1, plus the length), never by a
	 * file's name or time, so a changed file is always hashed again.
	 *
	 * @param string $bytes Content to hash.
	 * @return string Lowercase hex sha256, the same string hash() returns.
	 */
	public static function content_sha256( string $bytes ): string {
		static $fast = null;
		static $memo = array();
		if ( null === $fast ) {
			$fast = in_array( 'xxh128', hash_algos(), true ) ? 'xxh128' : 'md5';
		}
		$key = $fast . ':' . hash( $fast, $bytes ) . ':' . strlen( $bytes );
		if ( isset( $memo[ $key ] ) ) {
			return $memo[ $key ];
		}
		$known = function_exists( 'wp_cache_get' ) ? wp_cache_get( $key, self::SHA256_GROUP ) : false;
		if ( is_string( $known ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $known ) ) {
			$memo[ $key ] = $known;
			return $known;
		}
		$sha = hash( 'sha256', $bytes );
		if ( count( $memo ) > 32 ) {
			$memo = array();
		}
		$memo[ $key ] = $sha;
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $key, $sha, self::SHA256_GROUP, DAY_IN_SECONDS );
		}
		return $sha;
	}

	/**
	 * The drop-in as it is installed: the template with this plugin's
	 * version in its header, so WordPress's Drop-ins list and Site Health
	 * name the copy that is running, and with this plugin's includes/
	 * folder, which the drop-in searches first for its client classes.
	 *
	 * @return string '' when the template cannot be read.
	 */
	public static function dropin_source(): string {
		$path = ( defined( 'XSPEED_DIR' ) ? XSPEED_DIR : plugin_dir_path( __DIR__ ) . '../' ) . 'includes/object-cache.php';
		if ( ! is_readable( $path ) ) {
			return '';
		}
		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the plugin's own template.
		if ( ! is_string( $contents ) ) {
			return '';
		}
		// The drop-in loads its client classes from this folder first, so it
		// finds them whatever the plugin folder is called (#1017).
		$includes = realpath( dirname( $path ) );
		$includes = false !== $includes ? $includes : dirname( $path );
		return str_replace(
			array( '{{XSPEED_VERSION}}', '{{XSPEED_INCLUDES_DIR}}' ),
			array( defined( 'XSPEED_VERSION' ) ? (string) XSPEED_VERSION : '0', str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $includes ) ),
			$contents
		);
	}

	/**
	 * Replace a file in one step: write a temporary file beside it, then
	 * rename it over the target. A request that loads the drop-in while it
	 * is being written gets the old file or the new one, never half of
	 * either, which on a drop-in loaded before WordPress is a fatal error.
	 *
	 * @param \WP_Filesystem_Base $fs       Direct filesystem.
	 * @param string              $target   File to replace.
	 * @param string              $contents New contents.
	 * @return bool
	 */
	private static function write_atomic( $fs, string $target, string $contents ): bool {
		$tmp = dirname( $target ) . '/.' . basename( $target, '.php' ) . '-' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.tmp';
		if ( ! $fs->put_contents( $tmp, $contents, FS_CHMOD_FILE ) ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}
		// WP_Filesystem::move() deletes the target before renaming, which is
		// the window this exists to close; rename() replaces it atomically.
		if ( ! @rename( $tmp, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- see above; failure is reported.
			wp_delete_file( $tmp );
			return false;
		}
		self::invalidate_compiled( $target );
		return true;
	}

	/**
	 * Live connection test against the configured backend. Never throws;
	 * returns a structured pass/fail the UI can show before we write anything.
	 *
	 * @param array $opts Settings array (backend, redis_host, ...).
	 * @return array{ok:bool,backend:string,message:string,latency_ms:?float}
	 */
	public static function test_connection( array $opts ): array {
		$result = self::run_test_connection( $opts );
		// A probe stored and read back on the server the site uses means the
		// refused write the Object Cache screen shows is in the past. (#1071)
		if ( ! empty( $result['ok'] ) && 'redis' === (string) ( $opts['backend'] ?? 'redis' ) && self::server_of( $opts ) === self::configured_server() ) {
			self::clear_write_refusal();
		}
		return $result;
	}

	/** test_connection() without the bookkeeping. */
	private static function run_test_connection( array $opts ): array {
		$backend = (string) ( $opts['backend'] ?? 'redis' );
		$start   = microtime( true );
		// Named in an error thrown past the client's own messages, so a failed
		// Enable says which server it tried. (#1027)
		$where = '';

		try {
			if ( 'memcached' === $backend ) {
				$host    = self::without_userinfo( self::str( $opts, 'memcached_host', '127.0.0.1' ) );
				$port    = self::int( $opts, 'memcached_port', 11211 );
				$timeout = self::int( $opts, 'connection_timeout', 1 );

				// Prefer the ext/memcached extension (libmemcached).
				if ( class_exists( '\\Memcached' ) ) {
					$mc = new \Memcached();
					$mc->addServer( $host, $port );
					$stats = @$mc->getStats();
					$ok    = is_array( $stats ) && ! empty( array_filter( $stats ) );
					return self::test_result(
						$ok,
						$backend,
						$ok ? "Connected to Memcached at {$host}:{$port} (ext/memcached)." : "Could not reach Memcached at {$host}:{$port}.",
						$start
					);
				}

				// Pure-PHP fallback — our own client, zero dependencies.
				$mc = new Memcached_Client( $host, $port, (float) $timeout );
				if ( ! $mc->connect() ) {
					return self::test_result( false, $backend, "Could not connect to Memcached at {$host}:{$port}." );
				}
				$ver = $mc->version();
				$mc->close();
				$ok = ( false !== $ver );
				return self::test_result(
					$ok,
					$backend,
					$ok ? "Connected to Memcached at {$host}:{$port} (built-in client)." : "Memcached at {$host}:{$port} did not respond.",
					$start
				);
			}

			// Redis. Prefer the phpredis extension (faster C client); fall back
			// to xSpeed's own dependency-free Redis_Client (pure-PHP RESP over a
			// socket) so Redis works even without the extension — true
			// plug-and-play, no bundled library.
			$host    = self::str( $opts, 'redis_host', '127.0.0.1' );
			$port    = self::int( $opts, 'redis_port', 6379 );
			$timeout = self::int( $opts, 'connection_timeout', 1 );
			$user    = self::str( $opts, 'redis_user', '' );
			$pass    = self::str( $opts, 'redis_password', '' );
			$db      = self::int( $opts, 'redis_database', 0 );
			// A socket path has no port. phpredis opens a socket only when the
			// port is below 1, and the messages should name the path the user
			// typed rather than "path:6379". (#566)
			// A host may carry a login (user:pass@host) when it came from
			// WP_REDIS_CONFIG or a define. (#1065)
			$host   = self::without_userinfo( $host );
			$socket = Redis_Client::socket_path( $host );
			$where  = '' !== $socket ? $socket : "{$host}:{$port}";

			if ( 'standalone' !== self::topology( $opts ) || Redis_Topology::is_tls( self::str( $opts, 'redis_scheme', 'tcp' ), $host ) ) {
				return self::test_topology( $opts, $start );
			}

			// The client the drop-in will run, so a test passed on phpredis is
			// not reported for a site that chose the bundled client.
			$client = self::test_client( $opts, class_exists( '\\Redis' ), class_exists( 'Relay\\Relay' ) );
			if ( 'builtin' !== $client ) {
				$redis     = 'relay' === $client ? new \Relay\Relay() : new \Redis();
				$label     = 'relay' === $client ? 'Relay' : 'phpredis';
				// A read timeout, or Test connection against a Redis that has
				// stopped answering holds the admin request for a minute.
				$read      = (float) self::int( $opts, 'read_timeout', 1 );
				// phpredis throws on a refused connection where the bundled
				// client returns false. Both name the server, so the admin
				// sees which one a switch or Test connection tried. (#936)
				try {
					$connected = '' !== $socket
						? @$redis->connect( $socket, 0, $timeout, null, 0, $read )
						: @$redis->connect( $host, $port, $timeout, null, 0, $read );
				} catch ( \Throwable $e ) {
					return self::test_result( false, $backend, "Could not connect to Redis at {$where}: " . $e->getMessage() );
				}
				if ( ! $connected ) {
					return self::test_result( false, $backend, "Could not connect to Redis at {$where}." );
				}
				// Redis 6+ ACL: when a username is set, authenticate as that user
				// (phpredis ≥ 5.3 accepts ['user'=>..,'pass'=>..]); otherwise keep
				// the legacy password-only form that authenticates as `default`.
				$auth_ok = self::phpredis_auth( $redis, $user, $pass );
				if ( null !== $auth_ok && ! $auth_ok ) {
					return self::test_result( false, $backend, '' !== $user ? 'Redis authentication failed — check the Redis user + password (ACL).' : 'Redis authentication failed — check the password.' );
				}
				if ( $db > 0 && ! @$redis->select( $db ) ) {
					return self::test_result( false, $backend, "Could not select Redis database {$db}." );
				}
				$pong = @$redis->ping();
				$ok   = ( '+PONG' === $pong || true === $pong || 'PONG' === $pong );
				if ( ! $ok ) {
					return self::test_result( false, $backend, "Redis at {$where} did not respond to PING.", $start );
				}
				// Write-verification: PING only proves auth, not that the user can
				// STORE data. ACL-namespaced hosts (xCloud) restrict a user to a
				// key pattern (~redis:<id>:*); a SET outside it is NOPERM-denied and
				// the drop-in's @$redis->set() swallows it — enable() would then
				// green-light a cache that silently persists nothing. Do a real
				// SET/GET/DEL round-trip on a probe key built with the user's key
				// prefix so a namespace restriction is caught here. (FBS-83118 OC-2)
				$probe = self::probe_key( $opts );
				$set   = @$redis->set( $probe, '1', 5 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- NOPERM/denied is the negative answer we report, not a fatal.
				$got   = @$redis->get( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same.
				@$redis->del( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort cleanup.
				if ( ! $set || '1' !== (string) $got ) {
					return self::test_result( false, $backend, self::write_denied_message( $opts, $where ), $start );
				}
				return self::test_result( true, $backend, self::with_prefix_advisory( "Connected to Redis at {$where} ({$label})." . self::client_note( $opts, $client ), $opts ), $start );
			}

			// Pure-PHP fallback — our own client, zero dependencies.
			$rc = new Redis_Client( $host, $port, (float) $timeout, false, (float) self::int( $opts, 'read_timeout', 1 ) );
			if ( ! $rc->connect() ) {
				return self::test_result( false, $backend, "Could not connect to Redis at {$where}." );
			}
			// Authenticate when a user OR a password is set. Gating on password
			// alone skipped auth for the "ACL user + empty password" case, which
			// then failed later at PING with a misleading message. (FBS-83118 OC-1)
			if ( ( '' !== $pass || '' !== $user ) && false === $rc->auth( $pass, $user ) ) {
				$rc->close();
				return self::test_result( false, $backend, '' !== $user ? 'Redis authentication failed — check the Redis user + password (ACL).' : 'Redis authentication failed — check the password.' );
			}
			if ( $db > 0 ) {
				$rc->select( $db );
			}
			$pong = $rc->ping();
			$ok   = ( is_string( $pong ) && false !== stripos( $pong, 'PONG' ) );
			if ( ! $ok ) {
				$rc->close();
				return self::test_result( false, $backend, "Redis at {$where} did not respond to PING.", $start );
			}
			// Write-verification round-trip — same rationale as the phpredis path
			// above. (FBS-83118 OC-2)
			$probe = self::probe_key( $opts );
			$set   = $rc->set( $probe, '1' );
			$got   = $rc->get( $probe );
			$rc->del( $probe );
			$rc->close();
			if ( ! $set || '1' !== (string) $got ) {
				return self::test_result( false, $backend, self::write_denied_message( $opts, $where ), $start );
			}
			return self::test_result( true, $backend, self::with_prefix_advisory( "Connected to Redis at {$where} (built-in client)." . self::client_note( $opts, 'builtin' ), $opts ), $start );
		} catch ( \Throwable $e ) {
			// phpredis throws on an OOM, READONLY or NOPERM reply: Redis is
			// connected and refused the test write, which is not a connection fault.
			if ( preg_match( '/\A(?:ERR\s+)?(OOM|READONLY|NOPERM)\b/', $e->getMessage() ) ) {
				return self::test_result( false, $backend, 'Redis refused the test write: ' . $e->getMessage() );
			}
			return self::test_result( false, $backend, 'Connection error: ' . $e->getMessage() . ( '' !== $where ? ' (Redis at ' . $where . ')' : '' ) );
		}
	}

	/**
	 * The Redis client the drop-in picks for a single server, the same way
	 * as its redis_client_choice(): Relay when chosen and loaded, phpredis
	 * unless the bundled client is chosen, else the bundled client.
	 *
	 * @param array $opts     Settings array.
	 * @param bool  $phpredis Whether the phpredis extension is loaded.
	 * @param bool  $relay    Whether the Relay extension is loaded.
	 * @return string 'relay', 'phpredis' or 'builtin'.
	 */
	private static function test_client( array $opts, bool $phpredis, bool $relay ): string {
		$want = Redis_Topology::read_client( 'redis_client', $opts['redis_client'] ?? 'auto' );
		if ( 'relay' === $want && $relay ) {
			return 'relay';
		}
		if ( 'builtin' !== $want && $phpredis ) {
			return 'phpredis';
		}
		return 'builtin';
	}

	/**
	 * Test connection for TLS, replication, Sentinel and Cluster, through
	 * the bundled client: find the server the drop-in would write to, then
	 * AUTH, PING and the same write probe as a single server.
	 *
	 * @param array $opts  Settings array.
	 * @param float $start Start time.
	 * @return array{ok:bool,backend:string,message:string,latency_ms:?float}
	 */
	private static function test_topology( array $opts, float $start ): array {
		$mode   = self::topology( $opts );
		$error  = '';
		$target = self::redis_target( $opts, $error );
		$labels = array(
			'standalone'  => '',
			'replication' => ' (replication primary)',
			'sentinel'    => '',
			'cluster'     => '',
		);
		if ( null === $target ) {
			$detail = self::connect_detail( $error );
			if ( 'sentinel' === $mode ) {
				/* translators: %s: why no sentinel answered. */
				return self::test_result( false, 'redis', sprintf( __( 'No sentinel named a primary for this service. %s', 'xspeed' ), $detail ) );
			}
			/* translators: %s: why no cluster node answered. */
			return self::test_result( false, 'redis', sprintf( __( 'No cluster node said which server holds this site\'s keys. %s', 'xspeed' ), $detail ) );
		}
		$where = $target['host'] . ':' . $target['port'] . $labels[ $mode ];
		if ( '' !== $target['where'] ) {
			$where .= ' (' . $target['where'] . ')';
		}
		$rc = new Redis_Client( $target['host'], $target['port'], (float) self::int( $opts, 'connection_timeout', 1 ), false, (float) self::int( $opts, 'read_timeout', 1 ), $target['tls'] );
		if ( ! $rc->connect() ) {
			if ( null !== $target['tls'] ) {
				/* translators: 1: host and port, 2: why the TLS connection failed. */
				return self::test_result( false, 'redis', sprintf( __( 'Could not open a TLS connection to Redis at %1$s. %2$s Check the CA file and the host name on the certificate.', 'xspeed' ), $where, self::connect_detail( $rc->connect_error() ) ) );
			}
			/* translators: %s: host and port. */
			return self::test_result( false, 'redis', sprintf( __( 'Could not connect to Redis at %s.', 'xspeed' ), $where ) );
		}
		$user = self::str( $opts, 'redis_user', '' );
		$pass = self::str( $opts, 'redis_password', '' );
		if ( ( '' !== $pass || '' !== $user ) && false === $rc->auth( $pass, $user ) ) {
			$closed = self::tls_closed_result( $rc, $where );
			$rc->close();
			return $closed ?? self::test_result( false, 'redis', '' !== $user ? __( 'Redis authentication failed. Check the Redis username and password (ACL).', 'xspeed' ) : __( 'Redis authentication failed. Check the password.', 'xspeed' ) );
		}
		$db = 'cluster' === $mode ? 0 : self::int( $opts, 'redis_database', 0 );
		if ( $db > 0 && false === $rc->select( $db ) ) {
			$closed = self::tls_closed_result( $rc, $where );
			$rc->close();
			/* translators: %d: database number. */
			return $closed ?? self::test_result( false, 'redis', sprintf( __( 'Could not select Redis database %d.', 'xspeed' ), $db ) );
		}
		$probe = self::probe_key( $opts );
		$set   = $rc->set( $probe, '1' );
		$got   = $rc->get( $probe );
		$rc->del( $probe );
		// With no password set, the probe is the first command, so a server
		// that wants a client certificate closes the connection here, and
		// "check the key prefix" sent admins the wrong way. (#1071)
		$closed = ( ! $set || '1' !== (string) $got ) ? self::tls_closed_result( $rc, $where ) : null;
		$rc->close();
		if ( null !== $closed ) {
			return $closed;
		}
		if ( ! $set || '1' !== (string) $got ) {
			return self::test_result( false, 'redis', self::write_denied_message( $opts, $where ), $start );
		}
		// The bundled client found the server and proved the login; the
		// drop-in talks to it with the client chosen in the settings, so that
		// client is tested too. (#1071)
		$client = self::test_client( $opts, class_exists( '\\Redis' ), class_exists( 'Relay\\Relay' ) );
		if ( 'builtin' !== $client ) {
			$failed = self::ext_probe( $client, $target, $opts, $where );
			if ( null !== $failed ) {
				return self::test_result( false, 'redis', $failed, $start );
			}
		}
		$how = null !== $target['tls'] ? __( 'over TLS', 'xspeed' ) : __( 'without TLS', 'xspeed' );
		/* translators: 1: host and port, 2: "over TLS" or "without TLS", 3: Redis client name. */
		$message = sprintf( __( 'Connected to Redis at %1$s %2$s (%3$s).', 'xspeed' ), $where, $how, self::client_label( $client ) );
		return self::test_result( true, 'redis', self::with_prefix_advisory( $message . self::client_note( $opts, $client ), $opts ), $start );
	}

	/** The name a Redis client goes by in messages. */
	private static function client_label( string $client ): string {
		if ( 'relay' === $client ) {
			return 'Relay';
		}
		return 'phpredis' === $client ? 'phpredis' : __( 'built-in client', 'xspeed' );
	}

	/**
	 * ' Relay is chosen but not loaded ...' when the client chosen in the
	 * settings is not the one the site will run, else ''.
	 */
	private static function client_note( array $opts, string $client ): string {
		$want = Redis_Topology::read_client( 'redis_client', $opts['redis_client'] ?? 'auto' );
		if ( 'relay' === $want && 'relay' !== $client ) {
			/* translators: %s: the Redis client the site runs instead. */
			return ' ' . sprintf( __( 'Relay is chosen but its PHP extension is not loaded, so the site uses %s.', 'xspeed' ), self::client_label( $client ) );
		}
		if ( 'phpredis' === $want && 'phpredis' !== $client ) {
			return ' ' . __( 'phpredis is chosen but its PHP extension is not loaded, so the site uses the built-in client.', 'xspeed' );
		}
		return '';
	}

	/**
	 * Connect to a server found by redis_target() with phpredis or Relay, as
	 * the drop-in's open_redis() does, then log in, select and run the write
	 * probe.
	 *
	 * @param string $client 'phpredis' or 'relay'.
	 * @param array  $target redis_target() answer.
	 * @param array  $opts   Settings array.
	 * @param string $where  Server, for messages.
	 * @return string|null Why it failed, or null when it passed.
	 */
	private static function ext_probe( string $client, array $target, array $opts, string $where ): ?string {
		$label   = self::client_label( $client );
		$timeout = (float) self::int( $opts, 'connection_timeout', 1 );
		$read    = (float) self::int( $opts, 'read_timeout', 1 );
		try {
			$redis = 'relay' === $client ? new \Relay\Relay() : new \Redis();
			$ok    = null !== $target['tls']
				? @$redis->connect( 'tls://' . $target['host'], (int) $target['port'], $timeout, null, 0, $read, array( 'stream' => $target['tls'] ) ) // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a refused connect is the answer we report.
				: @$redis->connect( $target['host'], (int) $target['port'], $timeout, null, 0, $read ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same.
			if ( ! $ok ) {
				/* translators: 1: Redis client name, 2: host and port. */
				return sprintf( __( '%1$s could not connect to Redis at %2$s, although the built-in client could. The site uses %1$s, so the cache would not work.', 'xspeed' ), $label, $where );
			}
			$auth = self::phpredis_auth( $redis, self::str( $opts, 'redis_user', '' ), self::str( $opts, 'redis_password', '' ) );
			if ( false === $auth ) {
				/* translators: %s: Redis client name. */
				return sprintf( __( 'Redis authentication failed with %s. Check the Redis username and password.', 'xspeed' ), $label );
			}
			$db = 'cluster' === $target['mode'] ? 0 : self::int( $opts, 'redis_database', 0 );
			if ( $db > 0 && ! @$redis->select( $db ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reported below.
				/* translators: 1: database number, 2: Redis client name. */
				return sprintf( __( 'Could not select Redis database %1$d with %2$s.', 'xspeed' ), $db, $label );
			}
			$probe = self::probe_key( $opts );
			$set   = @$redis->set( $probe, '1', 5 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a denied write is the answer we report.
			$got   = @$redis->get( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same.
			@$redis->del( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort cleanup.
			@$redis->close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort.
			if ( ! $set || '1' !== (string) $got ) {
				return self::write_denied_message( $opts, $where );
			}
		} catch ( \Throwable $e ) {
			/* translators: 1: Redis client name, 2: host and port, 3: the client's error. */
			return sprintf( __( '%1$s could not use Redis at %2$s: %3$s', 'xspeed' ), $label, $where, self::connect_detail( $e->getMessage() ) );
		}
		return null;
	}

	/**
	 * The result when a TLS server closed the connection at the first
	 * command. Under TLS 1.3 that is where a client certificate the server
	 * does not accept (or a missing one) fails, after the server's own
	 * certificate verified, so "check the password" would send the user the
	 * wrong way. Null when the connection is still open or not TLS.
	 */
	private static function tls_closed_result( Redis_Client $rc, string $where ): ?array {
		if ( ! $rc->is_tls() || $rc->is_connected() || '' === $rc->io_error() ) {
			return null;
		}
		/* translators: 1: host and port, 2: why the TLS connection closed. */
		return self::test_result( false, 'redis', sprintf( __( 'Redis at %1$s closed the TLS connection before login. %2$s Check the client certificate and key: the server did not accept them.', 'xspeed' ), $where, self::connect_detail( $rc->io_error() ) ) );
	}

	/** The part of a connect or TLS error worth showing, ending in a full stop. */
	private static function connect_detail( string $error ): string {
		$at = stripos( $error, 'OpenSSL Error messages:' );
		if ( false !== $at ) {
			$error = substr( $error, $at + 23 );
		}
		$error = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $error ) ) );
		if ( '' === $error ) {
			return '';
		}
		$error = strlen( $error ) > 200 ? substr( $error, 0, 200 ) : $error;
		return rtrim( $error, '.' ) . '.';
	}

	/**
	 * Redis glob metacharacters that must never appear unescaped in a SCAN
	 * MATCH pattern. `\` is the escape character itself.
	 */
	private const GLOB_METACHARS = '*?[]\\';

	/**
	 * Whether a salt contains Redis glob metacharacters.
	 *
	 * The salt is interpolated into the drop-in's scoped-flush patterns. The
	 * drop-in escapes it, so caching and purging are correct either way — but
	 * an explicit Cache Key Prefix exists to match a host's ACL namespace
	 * byte-for-byte, and a wildcard in it is almost always a typo rather than
	 * a real namespace. Reporting it on Test connection is the one place the
	 * user is already looking at their prefix.
	 *
	 * @param string $salt Effective salt.
	 * @return bool
	 */
	public static function salt_has_glob_metachars( string $salt ): bool {
		return strcspn( $salt, self::GLOB_METACHARS ) !== strlen( $salt );
	}

	/**
	 * Append a prefix advisory to an otherwise-successful connection message.
	 *
	 * @param string      $message   Success message.
	 * @param array       $opts      Settings array.
	 * @param string|null $site_salt The site's WP_CACHE_KEY_SALT; null to read the constant.
	 * @return string
	 */
	private static function with_prefix_advisory( string $message, array $opts, ?string $site_salt = null ): string {
		// Deliberately the TYPED prefix, not effective_salt(): this advisory
		// says "the field you are looking at probably has a typo in it". A
		// host-pinned WP_CACHE_KEY_SALT is not editable from this screen and
		// purges are correctly scoped regardless (the drop-in escapes it), so
		// warning about a host's own namespace would be noise on every ACL
		// host. A derived salt is glob-free by construction.
		$prefix = self::str( $opts, 'key_prefix', '' );
		if ( '' === $prefix || ! self::salt_has_glob_metachars( $prefix ) ) {
			return $message;
		}
		// Enable copies the site's WP_CACHE_KEY_SALT into the prefix, so it
		// arrives here as if typed. Nobody typed it, and a WordPress salt
		// nearly always holds one of these characters: the note showed on
		// every test of such a site. (#1233)
		if ( null === $site_salt ) {
			$site_salt = defined( 'WP_CACHE_KEY_SALT' ) && is_scalar( constant( 'WP_CACHE_KEY_SALT' ) ) ? (string) constant( 'WP_CACHE_KEY_SALT' ) : '';
		}
		if ( $prefix === $site_salt ) {
			return $message;
		}
		return $message . ' Note: the Cache key prefix contains one of * ? [ ] \\.'
			. ' Purges stay scoped to this site, but these are wildcard characters'
			. ' in Redis — check the prefix matches your host\'s key exactly.';
	}

	private static function test_result( bool $ok, string $backend, string $message, ?float $start = null ): array {
		return array(
			'ok'         => $ok,
			'backend'    => $backend,
			'message'    => $message,
			'latency_ms' => $start ? round( ( microtime( true ) - $start ) * 1000, 2 ) : null,
		);
	}

	/**
	 * Authenticate a phpredis connection, honoring Redis 6+ ACL usernames.
	 *
	 * Returns null when no auth is needed (empty username AND password) so
	 * callers can distinguish "didn't try" from "tried and failed". When a
	 * username is present we pass ['user'=>..,'pass'=>..] which phpredis
	 * ≥ 5.3 maps to the two-argument AUTH; otherwise the legacy
	 * password-only form authenticates as the built-in `default` user.
	 *
	 * @param \Redis $redis Connected phpredis instance.
	 * @param string $user  ACL username; '' = default user.
	 * @param string $pass  Password.
	 * @return bool|null    true/false on auth attempt, null if none needed.
	 */
	private static function phpredis_auth( $redis, string $user, string $pass ) {
		if ( '' === $user && '' === $pass ) {
			return null;
		}
		try {
			if ( '' !== $user ) {
				return (bool) @$redis->auth( array( 'user' => $user, 'pass' => $pass ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- phpredis throws on bad auth; we report it as a failed test, not a fatal.
			}
			return (bool) @$redis->auth( $pass ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same.
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Resolve the salt that namespaces this site's cache keys.
	 *
	 * An explicit Cache Key Prefix always wins — on ACL/namespaced hosts
	 * (xCloud) it MUST match the host's "Redis Object Cache Key" or writes are
	 * denied (NOPERM), so we never override what the user typed.
	 *
	 * When the field is blank we derive a stable, per-site salt instead of
	 * falling back to an empty one. An empty salt makes every key look like
	 * `:{prefix}:{group}:{key}` — identical on every install — so two sites
	 * sharing one Redis/Memcached server collide. That is not a theoretical
	 * clash: `blog-details` / `blog-lookup` are how WordPress resolves which
	 * site a request belongs to, so the second site reads the first site's
	 * entries and redirects to it.
	 *
	 * The derived value is a hash of the site URL plus the DB name/prefix, so
	 * it is unique per install, stable across requests (no cache churn), and
	 * safe to embed in wp-config.php.
	 *
	 * On Redis without Cluster the derived salt is the short one of #1181
	 * (short_salt()), the 14-character one written by an earlier enable
	 * included. Any other salt is used as it is.
	 *
	 * @param array $opts Settings array.
	 * @return string Non-empty salt.
	 */
	public static function effective_salt( array $opts ): string {
		$salt = self::salt_rule( $opts, true );
		return self::shortens( $opts ) ? self::short_salt( $salt ) : $salt;
	}

	/**
	 * The salt a drop-in from before #1181 uses on this site: the long
	 * keys, their `{salt}:generation` counter and the stats of that time
	 * sit under it. The same as effective_salt() unless the salt is derived.
	 *
	 * @param array $opts Settings array.
	 * @return string
	 */
	public static function legacy_salt( array $opts ): string {
		return self::salt_rule( $opts, true );
	}

	/**
	 * Whether the derived salt is shortened: on Redis without Cluster. The
	 * drop-in decides the same way (see its $lsalt). Memcached cannot list
	 * its keys to clear the old namespace, and on Cluster the two counters
	 * would sit in different hash slots.
	 */
	private static function shortens( array $opts ): bool {
		return 'redis' === (string) ( $opts['backend'] ?? 'redis' ) && 'cluster' !== (string) ( $opts['redis_topology'] ?? 'standalone' );
	}

	/**
	 * The short form of the derived salt (#1181), for the salt the old rule
	 * resolves to: derive_salt() for the 14-character legacy_derived_salt(),
	 * any other salt unchanged. A host's or admin's salt is never touched,
	 * since an ACL host grants `~{salt}:*` and nothing else. The drop-in's
	 * xspeed_oc_key_salt() is the same rule.
	 *
	 * @param string $salt Salt by the old rule.
	 * @return string
	 */
	public static function short_salt( string $salt ): string {
		return self::legacy_derived_salt() === $salt ? self::derive_salt() : $salt;
	}

	/**
	 * The salt XSPEED_OC_SALT is written with. A value already written that
	 * the rule still resolves to stays as it is: a drop-in from before
	 * #1181 reads the same line, and the long keys it names are retired by
	 * the reclaim under that salt. A new line gets effective_salt(), so a
	 * new site writes the short derived salt.
	 *
	 * @param array $opts Settings array.
	 * @return string
	 */
	private static function salt_to_write( array $opts ): string {
		$rule = self::salt_rule( $opts, true );
		if ( defined( 'XSPEED_OC_SALT' ) && (string) constant( 'XSPEED_OC_SALT' ) === $rule ) {
			return $rule;
		}
		return self::effective_salt( $opts );
	}

	/**
	 * effective_salt()'s rule, optionally without the salt our own block
	 * already defines.
	 *
	 * Disable asks "is this XSPEED_OC_SALT line ours?" while that very line
	 * is what XSPEED_OC_SALT holds, so it must not trust it: it asks what the
	 * first write would have produced instead. (#1033)
	 *
	 * @param array $opts          Settings array.
	 * @param bool  $trust_written Whether a defined XSPEED_OC_SALT wins.
	 */
	private static function salt_rule( array $opts, bool $trust_written ): string {
		$prefix = self::str( $opts, 'key_prefix', '' );
		if ( '' !== $prefix ) {
			return $prefix;
		}

		// A salt WE already wrote is authoritative over a fresh derivation.
		// The keys in the backend are named after it, so re-deriving a
		// different value would orphan every one of them — a needless
		// cache-cooling on an install that is already correctly namespaced.
		// This matters because the derived salt's rule was corrected (see seed()):
		// without this branch, the next wp-config sync would rewrite the block
		// with a new salt and throw away a warm cache on every existing site.
		if ( $trust_written && defined( 'XSPEED_OC_SALT' ) && '' !== (string) constant( 'XSPEED_OC_SALT' ) ) {
			return (string) constant( 'XSPEED_OC_SALT' );
		}

		// A salt the HOST pinned in its own wp-config (outside our block) is
		// the next authority. On ACL/namespaced Redis the host grants write
		// access to that namespace and no other, so replacing it with a
		// derived value gets every write denied (NOPERM) and the site silently
		// stops caching.
		// WP_REDIS_PREFIX is checked alongside WP_CACHE_KEY_SALT and before it,
		// matching the order the schema and the drop-in resolve (#398). It is
		// the name Redis Object Cache uses and the one managed hosts actually
		// write, so honouring only the older alias left the commonest
		// ACL-namespaced case deriving a salt the host denies writes to.
		foreach ( array( 'WP_REDIS_PREFIX', 'WP_CACHE_KEY_SALT' ) as $name ) {
			if ( defined( $name ) && '' !== (string) constant( $name ) ) {
				return (string) constant( $name );
			}
		}

		return self::legacy_derived_salt();
	}

	/**
	 * The seed of the stable per-site salt for installs that left Cache Key
	 * Prefix blank. Distinct per install: the site URL separates sites
	 * sharing a database, and DB name + table prefix separate installs
	 * sharing a domain (e.g. subdirectory installs).
	 *
	 * This MUST stay byte-identical to the drop-in's xspeed_oc_seed(), which
	 * is the harder constraint of the two: the drop-in loads from
	 * wp-settings.php before `$wpdb` exists, so it can only read constants and
	 * the `$table_prefix` global that wp-config.php itself assigns. Normally
	 * the two never both run — enable() writes XSPEED_OC_SALT and both sides
	 * read that constant — but where wp-config is NOT writable no constant is
	 * ever written, and then both fallbacks are live at once in different
	 * processes. Seeding them differently made "Test connection" verify a
	 * different key space than the cache actually writes to: on ACL/namespaced
	 * Redis (xCloud) that reports success while writes are refused, or reports
	 * a failure while caching is fine. (PR #390 QA round 2, issue 2)
	 *
	 * Two specific traps this alignment closes:
	 *
	 *   - WP_HOME / WP_SITEURL are OPTIONAL and absent from a stock
	 *     wp-config.php, so the drop-in's URL part is usually EMPTY while
	 *     get_site_url() always returns a real URL. Using get_site_url() here
	 *     therefore diverged on virtually every default install, not just an
	 *     exotic one — so this reads the same constants, and appends ABSPATH
	 *     on the same condition, rather than reaching for the richer value.
	 *   - `$wpdb->prefix` is PER-BLOG on multisite (`wp_2_` on a sub-site)
	 *     while `$table_prefix` is always the base prefix. The drop-in reads
	 *     the salt once and separates sub-sites with blog_prefix instead, so
	 *     `$table_prefix` is the value that matches; `$wpdb->prefix` would
	 *     hand every sub-site a different salt.
	 *
	 * @return string
	 */
	private static function seed(): string {
		global $table_prefix;

		$url = '';
		if ( defined( 'WP_HOME' ) ) {
			$url = (string) WP_HOME;
		} elseif ( defined( 'WP_SITEURL' ) ) {
			$url = (string) WP_SITEURL;
		}

		$parts = array(
			$url,
			defined( 'DB_NAME' ) ? (string) DB_NAME : '',
			isset( $table_prefix ) ? (string) $table_prefix : '',
		);
		if ( '' === $url ) {
			$parts[] = defined( 'ABSPATH' ) ? (string) ABSPATH : '';
		}

		$seed = implode( '|', $parts );
		if ( '' === trim( $seed, '|' ) ) {
			// Nothing identifying available. Mirrors the drop-in's own
			// last-resort seed so the two still agree.
			$seed = 'xspeed';
		}

		return $seed;
	}

	/**
	 * The derived salt of every version up to #1181: `xs` and 12 hex
	 * digits of the seed. A drop-in from before the update derives it.
	 */
	private static function legacy_derived_salt(): string {
		return 'xs' . substr( md5( self::seed() ), 0, 12 );
	}

	/**
	 * The derived salt (#1181): 8 base-36 characters of the seed, 6 bytes
	 * shorter on every Redis key than legacy_derived_salt(). It must stay
	 * byte-identical to the drop-in's xspeed_oc_key_salt().
	 *
	 * 36^8 = 2.8e12 values (41.4 bits). Among n sites sharing one Redis the
	 * chance any two match is about n^2 / (2 * 36^8): 1.8e-9 for 100 sites,
	 * 1.8e-7 for 1,000 and 1.8e-5 for 10,000. Its length differs from the
	 * old 14, so the two can never be taken for each other.
	 */
	private static function derive_salt(): string {
		// 11 hex digits (44 bits) folded into 36^8, exact in a float.
		$n = fmod( (float) hexdec( substr( md5( self::seed() ), 0, 11 ) ), 2821109907456.0 );
		return str_pad( base_convert( sprintf( '%.0f', $n ), 10, 36 ), 8, '0', STR_PAD_LEFT );
	}

	/**
	 * Build a probe key for the write-verification round-trip. It must land in
	 * the same key space the drop-in writes to, so an ACL namespace restriction
	 * (~<prefix>:*) is exercised. The drop-in salts keys as
	 * `{salt}:{prefix}:{group}:{key}`, so prefixing the probe with the same
	 * salt makes it match the allowed pattern on namespaced hosts (xCloud)
	 * while staying harmless everywhere else.
	 *
	 * @param array $opts Settings array.
	 * @return string
	 */
	private static function probe_key( array $opts ): string {
		return self::key_salt( $opts ) . ':xspeed-oc-probe';
	}

	/**
	 * Message for a connect-OK-but-write-denied result. Points ACL/namespaced
	 * hosts at the fix (match the key prefix to the host's Redis Object Cache
	 * Key), which is exactly the xCloud failure mode. (FBS-83118 OC-2)
	 *
	 * @param array  $opts  Settings array.
	 * @param string $where host:port, or the socket path.
	 * @return string
	 */
	private static function write_denied_message( array $opts, string $where ): string {
		$has_prefix = '' !== self::str( $opts, 'key_prefix', '' );
		$hint       = $has_prefix
			? 'The Redis user may lack write permission for this key prefix (NOPERM).'
			: 'On ACL/namespaced Redis (e.g. xCloud), set Cache key prefix to the host\'s "Redis Object Cache Key" so writes land in the permitted namespace.';
		return "Connected to Redis at {$where}, but the cache could not store data. {$hint}";
	}

	/**
	 * The refusal for a caller who may not change what every site of a
	 * network shares, or null when the change may go ahead.
	 *
	 * The drop-in and its wp-config.php lines serve every site. The panel's
	 * routes checked this, but the migration import called enable() with no
	 * check, so a site administrator's import installed the object cache for
	 * the whole network (#1081). Checked here, every path is covered.
	 *
	 * @param string[] $steps The steps the caller's answer reports, all false.
	 * @return array|null
	 */
	private static function network_refused( array $steps ): ?array {
		if ( ! class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Principal' ) || \XSpeed\Modules\Mcp\Mcp_Principal::may_reach_network() ) {
			return null;
		}
		return array(
			'ok'      => false,
			'code'    => 'capability_required',
			'message' => __( 'On a multisite network the object cache drop-in and its wp-config.php settings serve every site, so turning the object cache on or off needs a network administrator.', 'xspeed' ),
			'steps'   => array_fill_keys( $steps, false ),
		);
	}

	/**
	 * Full plug-and-play enable: test → write wp-config constants → install
	 * drop-in → verify. Reversible via disable(). Returns a structured result
	 * the REST/UI layer surfaces directly.
	 *
	 * @param array $opts Settings array.
	 * @return array{ok:bool,message:string,steps:array<string,bool>,test:array,detect:array}
	 */
	public static function enable( array $opts, array $args = array() ): array {
		$network = self::network_refused( array( 'connection', 'wp_config', 'drop_in', 'verified' ) );
		if ( null !== $network ) {
			return $network;
		}
		/*
		 * Another plugin's object-cache.php is a switch, not an install: its
		 * owner has to be out of the picture first or it puts its file back
		 * (W3TC on the next admin request, LiteSpeed on its next save). The
		 * panel always refused here while REST, CLI and MCP overwrote the
		 * file, so every entry point now refuses unless the caller asked for
		 * the switch. (#686)
		 */
		if ( self::foreign_dropin_present() ) {
			if ( empty( $args['takeover'] ) ) {
				$owner = Object_Cache_Takeover::owner();
				return array(
					'ok'             => false,
					'needs_takeover' => true,
					// A refused owner keeps its own code; any other owner only
					// needs the switch to be asked for.
					'code'           => Object_Cache_Takeover::STRATEGY_REFUSE === $owner['strategy'] && '' !== $owner['code'] ? $owner['code'] : 'needs_takeover',
					'message'        => Object_Cache_Takeover::refusal_message( $owner ),
					'steps'          => array(
						'connection' => false,
						'wp_config'  => false,
						'drop_in'    => false,
						'verified'   => false,
					),
					'owner'          => $owner,
					'detect'         => self::detect( true ),
				);
			}
			return Object_Cache_Takeover::run( $opts );
		}

		$refusal = 'redis' === (string) ( $opts['backend'] ?? 'redis' ) && ! self::is_our_dropin_present() ? self::config_refusal() : '';
		if ( '' !== $refusal ) {
			return array(
				'ok'      => false,
				'code'    => 'unsupported_config',
				'message' => $refusal,
				'steps'   => array(
					'connection' => false,
					'wp_config'  => false,
					'drop_in'    => false,
					'verified'   => false,
				),
				'detect'  => self::detect( true ),
			);
		}

		// Enabling from scratch starts a new session, so an earlier switch's
		// record no longer describes anything to put back. Re-running enable
		// over our own drop-in (a re-sync, an import) keeps it.
		if ( ! self::is_our_dropin_present() ) {
			Object_Cache_Takeover::forget();
		}
		return self::install( $opts );
	}

	/**
	 * Test, write the wp-config block and install our drop-in. The shared
	 * second half of enable() and of a switch from another plugin; neither
	 * calls it while a foreign drop-in is in place.
	 *
	 * @param array      $opts Settings array.
	 * @param array|null $test A connection test already run moments ago.
	 * @return array{ok:bool,message:string,steps:array<string,bool>,test:array,detect:array}
	 */
	public static function install( array $opts, ?array $test = null ): array {
		$steps = array(
			'connection' => false,
			'wp_config'  => false,
			'drop_in'    => false,
			'verified'   => false,
		);

		// 1. Don't write anything until the backend actually answers.
		$test = $test ?? self::test_connection( $opts );
		if ( ! $test['ok'] ) {
			return array(
				'ok'      => false,
				'message' => 'Could not enable: ' . $test['message'],
				'steps'   => $steps,
				'test'    => $test,
				'detect'  => self::detect( true ),
			);
		}
		$steps['connection'] = true;

		// Values from an earlier xSpeed session are still in Redis (keys
		// have no TTL, `alloptions` included), and the drop-in would read
		// them back as current. Only when ours is not already the live cache:
		// re-running enable over a working install must not cool it.
		$was_live = self::our_dropin_is_live();
		if ( ! $was_live ) {
			self::purge_namespace( $opts );
		}

		// 2. Write the XSPEED_OC_* constants into wp-config.php.
		$steps['wp_config'] = self::write_wp_config( $opts );

		// 3. Install our drop-in.
		$steps['drop_in'] = self::install_dropin();
		if ( $steps['drop_in'] ) {
			// Lets an admin load notice when another plugin replaces it.
			update_option( self::INSTALLED_OPTION, time(), false );
			if ( ! $was_live ) {
				self::delete_database_transients();
			}
		}

		// 4. Verify the drop-in is live (best-effort — wp_using_ext_object_cache
		//    reflects state only after the drop-in loads on the NEXT request, so
		//    we verify the file landed + constants are present this request).
		$detect            = self::detect();
		$steps['verified'] = $detect['drop_in_installed'] && self::wp_config_has_block();

		$all_ok = $steps['drop_in'] && ( $steps['wp_config'] || self::backend_uses_no_constants( $opts ) );

		return array(
			'ok'      => $all_ok,
			'message' => $all_ok
				? 'Object cache enabled. Drop-in installed and configured automatically.'
				: ( $steps['drop_in']
					? 'Drop-in installed, but wp-config.php is not writable — add the snippet manually (shown below).'
					: 'Could not install the object-cache drop-in (wp-content not writable).' ),
			'steps'   => $steps,
			'test'    => $test,
			'detect'  => $detect,
		);
	}

	/**
	 * Delete the transients WordPress kept in the options table before the
	 * object cache was on (#935).
	 *
	 * From the next request on, transients live in the object cache, so
	 * these rows are only read back while Redis is not in use, as values
	 * from before the cache was on. Those without an expiry are autoloaded,
	 * so every request carried them in `alloptions`, and Redis kept a second
	 * copy: on the blog benchmark fixture one 23 KB core transient doubled
	 * `alloptions`. Redis Object Cache deletes them on enable too. Only on a
	 * fresh enable, never over our live drop-in.
	 */
	private static function delete_database_transients(): void {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'esc_like' ) ) {
			return;
		}
		$transient = $wpdb->esc_like( '_transient_' ) . '%';
		$site      = $wpdb->esc_like( '_site_transient_' ) . '%';
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) && method_exists( $wpdb, 'get_blog_prefix' ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one bulk delete by prefix, which no WordPress API offers; the cache is flushed below.
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $id ) {
				$table = $wpdb->get_blog_prefix( (int) $id ) . 'options';
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE option_name LIKE %s OR option_name LIKE %s", $transient, $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one bulk delete by prefix; the table name comes from $wpdb.
			}
		} else {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $transient, $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one bulk delete by prefix, which no WordPress API offers; the cache is flushed below.
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * Full reverse of enable(): remove drop-in + strip our wp-config block.
	 *
	 * @return array{ok:bool,message:string,steps:array<string,bool>,detect:array}
	 */
	public static function disable( array $args = array() ): array {
		$network = self::network_refused( array( 'drop_in', 'wp_config' ) );
		if ( null !== $network ) {
			return $network;
		}
		// A drop-in owned by another plugin is left in place by
		// remove_dropin(), which then reports success because nothing of ours
		// is there to remove. Reporting "disabled" for that is a lie: the site
		// still has someone else's object cache running. Say so instead.
		$dropin = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/object-cache.php' : '';
		if ( '' !== $dropin && file_exists( $dropin ) && ! self::is_our_dropin_present() ) {
			// Asked to turn xSpeed's cache off, so stop reporting the file
			// as one that replaced ours.
			delete_option( self::INSTALLED_OPTION );
			return array(
				'ok'      => false,
				'message' => 'The object-cache drop-in belongs to another plugin, so xSpeed left it alone. Turn its object cache off in that plugin instead.',
				'steps'   => array(
					'drop_in'   => false,
					'wp_config' => false,
				),
				'detect'  => self::detect( true ),
			);
		}

		// A restore that cannot clear the previous plugin's old values is
		// refused before anything is removed, so the site keeps a working
		// object cache. The checks try every command the clear will send;
		// the clear itself then runs while ours is still in place, so one
		// that fails part way changes nothing of ours either. (#936)
		$restore  = ! empty( $args['restore'] ) && self::is_our_dropin_present();
		$snapshot = array();
		if ( $restore ) {
			$blocker = Object_Cache_Takeover::restore_blocker();
			if ( '' === $blocker ) {
				$blocker = Object_Cache_Takeover::clear_before_restore();
			}
			if ( '' !== $blocker ) {
				return self::restore_refused( $blocker );
			}
			$snapshot = self::snapshot_files();
		}

		// Empty our namespace before the drop-in goes, so a later enable
		// never reads this session's values back. Our cache stays loaded
		// until this request ends, so whatever it writes after this point
		// (a restore's own option writes) is flushed again at shutdown.
		// (#686)
		if ( self::is_our_dropin_present() ) {
			if ( self::our_dropin_is_live() ) {
				self::flush();
				add_action( 'shutdown', array( __CLASS__, 'purge_live_namespace' ), PHP_INT_MAX );
			} elseif ( class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ) {
				self::purge_namespace( (array) Settings_Manager::get( 'object-cache' ) );
			}
		}

		$dropin_removed = self::remove_dropin();
		$config_removed = self::remove_wp_config();

		/*
		 * The sidecar is the config on a host where wp-config.php is read-only,
		 * and it carries the Redis password. Leaving it behind would keep a
		 * plaintext credential on disk for a feature the admin just switched
		 * off, and a later re-enable would silently pick up stale credentials
		 * from a file nothing in this path had touched.
		 */
		self::delete_sidecar();
		if ( $dropin_removed ) {
			Object_Cache_Extensions::remove();
		}

		$message = $dropin_removed
			? 'Object cache disabled. Drop-in removed and wp-config.php cleaned.'
			: 'Could not remove the drop-in — wp-content may not be writable.';

		// Put back the plugin xSpeed switched from, when asked. Without the
		// ask, the record describes nothing any more.
		$restored = null;
		if ( $dropin_removed && $restore ) {
			$restored = Object_Cache_Takeover::restore();
			if ( ! $restored['ok'] ) {
				// All or nothing: the plugin is off again, so ours goes back
				// as it was, and the switch record was kept. (#936)
				$back = $restored['undone'] && self::put_back_files( $snapshot );
				if ( $back ) {
					remove_action( 'shutdown', array( __CLASS__, 'purge_live_namespace' ), PHP_INT_MAX );
				}
				return array(
					'ok'       => false,
					'restored' => false,
					'message'  => Object_Cache_Takeover::restore_failed_message( (string) ( $restored['problem'] ?? '' ), $back ),
					'steps'    => array(
						'drop_in'   => ! $back,
						'wp_config' => ! $back && $config_removed,
						'restored'  => false,
					),
					'detect'   => self::detect( true ),
				);
			}
			$message .= ' ' . $restored['message'];
		} elseif ( $dropin_removed ) {
			// Not put back, but its namespace is cleared all the same, so a
			// later manual re-enable does not start from the switch's
			// snapshot.
			Object_Cache_Takeover::discard();
		}

		// After a restore that failed has put ours back, so a replaced or
		// removed drop-in is still reported then. (#934, #936)
		if ( $dropin_removed ) {
			delete_option( self::INSTALLED_OPTION );
		}
		if ( $dropin_removed && function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::RECLAIM_HOOK );
			wp_unschedule_hook( self::DRAIN_HOOK );
		}

		return array(
			// Whether xSpeed's object cache is off. A requested restore that
			// did not complete returned above with ok false and xSpeed back.
			'ok'       => $dropin_removed,
			'restored' => null === $restored ? null : ( $restored['ok'] && empty( $restored['pending'] ) ),
			// A 1.4.x switch: xSpeed is off as asked, and turning the other
			// plugin's object cache back on is left to the admin. Not a
			// failure, so clients must not show it as one.
			'pending'  => null !== $restored && $restored['ok'] && ! empty( $restored['pending'] ),
			'message'  => $message,
			'steps'    => array(
				'drop_in'   => $dropin_removed,
				'wp_config' => $config_removed,
				'restored'  => null !== $restored && $restored['ok'] && empty( $restored['pending'] ),
			),
			'detect'   => self::detect( true ),
		);
	}

	/**
	 * Disable with restore, refused before anything changed.
	 *
	 * @param string $message Why.
	 * @return array
	 */
	private static function restore_refused( string $message ): array {
		return array(
			'ok'       => false,
			'restored' => false,
			'message'  => $message,
			'steps'    => array(
				'drop_in'   => false,
				'wp_config' => false,
				'restored'  => false,
			),
			'detect'   => self::detect( true ),
		);
	}

	/**
	 * The files disable() changes, as they are before it starts: our
	 * drop-in, wp-config.php and the sidecar. Null for a file that is not
	 * there or cannot be read.
	 *
	 * @return array<string,string|null>
	 */
	private static function snapshot_files(): array {
		$fs  = self::fs();
		$out = array();
		foreach ( array( WP_CONTENT_DIR . '/object-cache.php', ABSPATH . 'wp-config.php', self::sidecar_path() ) as $path ) {
			$contents     = $fs && file_exists( $path ) ? $fs->get_contents( $path ) : false;
			$out[ $path ] = is_string( $contents ) ? $contents : null;
		}
		return $out;
	}

	/**
	 * Write back what snapshot_files() read, where it differs now. Only
	 * after a restore that did not complete, with the previous plugin off
	 * again and its file gone.
	 *
	 * @param array<string,string|null> $snapshot snapshot_files().
	 * @return bool Whether our drop-in is back.
	 */
	private static function put_back_files( array $snapshot ): bool {
		$fs = self::fs();
		if ( ! $fs ) {
			return false;
		}
		foreach ( $snapshot as $path => $contents ) {
			if ( null === $contents ) {
				continue;
			}
			$now = file_exists( $path ) ? $fs->get_contents( $path ) : false;
			if ( $now !== $contents && $fs->put_contents( $path, $contents, FS_CHMOD_FILE ) ) {
				clearstatcache( true, $path );
				self::invalidate_compiled( $path );
			}
		}
		self::forget_our_constants();
		self::forget_sidecar();
		return self::is_our_dropin_present();
	}

	/**
	 * Copy our object-cache.php template into wp-content/. Mirrors
	 * Cache::install_dropin(): only overwrites our own file, backs up a
	 * foreign drop-in before replacing it.
	 *
	 * @param bool|null $generation_deferred Set when sync must wait for a safe generation change.
	 */
	public static function install_dropin( ?bool &$generation_deferred = null ): bool {
		$generation_deferred = false;
		$target              = WP_CONTENT_DIR . '/object-cache.php';
		$source_contents     = self::dropin_source();
		if ( '' === $source_contents ) {
			return false;
		}

		$fs = self::fs();
		if ( ! $fs ) {
			return false;
		}

		if ( file_exists( $target ) ) {
			$existing  = $fs->get_contents( $target );
			$is_xspeed = is_string( $existing ) && false !== strpos( $existing, self::DROPIN_TAG );

			if ( $is_xspeed ) {
				if ( $existing === $source_contents ) {
					return true;
				}
				// Requests running the old file and requests running the new
				// one overlap for a while, and they may not lay out or flush
				// keys the same way. Retire everything cached so far before
				// the switch, and again once the old requests are done. When
				// that cannot happen, the old file stays and the sync retries.
				if ( ! self::advance_generation() ) {
					$generation_deferred = true;
					return false;
				}
				$written = self::write_atomic( $fs, $target, $source_contents );
				if ( $written ) {
					self::schedule_generation_drain();
				}
				return $written;
			}

			// Foreign drop-in: keep a copy the web server never shows, as
			// the switch does (#1071), then remove it.
			Object_Cache_Takeover::backup_file( $target );
			$fs->delete( $target );
		}

		return self::write_atomic( $fs, $target, $source_contents );
	}

	/**
	 * Remove our drop-in (only if it's ours). Returns true when no xSpeed
	 * drop-in remains.
	 */
	public static function remove_dropin(): bool {
		$target = WP_CONTENT_DIR . '/object-cache.php';
		if ( ! file_exists( $target ) ) {
			return true;
		}
		$fs = self::fs();
		if ( ! $fs ) {
			return false;
		}
		$contents = $fs->get_contents( $target );
		if ( is_string( $contents ) && false !== strpos( $contents, self::DROPIN_TAG ) ) {
			wp_delete_file( $target );
			self::invalidate_compiled( $target );
			return ! file_exists( $target );
		}
		// Not ours — leave it, but report success (nothing of ours to remove).
		return true;
	}

	/**
	 * Write the XSPEED_OC_* constants between our markers in wp-config.php.
	 * Idempotent: replaces an existing block. Reversible via remove_wp_config().
	 */
	/** Sidecar holding the config when wp-config.php cannot be written. */
	private const SIDECAR_FILE = 'xspeed-object-cache.php';

	/**
	 * Absolute path of the config sidecar.
	 *
	 * Lives beside the drop-in in wp-content/ rather than under
	 * wp-content/cache/, which a purge empties -- losing the settings on the
	 * next purge would be a far stranger bug than the one this solves.
	 */
	public static function sidecar_path(): string {
		return WP_CONTENT_DIR . '/' . self::SIDECAR_FILE;
	}

	/**
	 * Write the config sidecar. Used when wp-config.php is not writable, which
	 * is the norm on several managed hosts -- there the panel could otherwise
	 * only ever tell the user to paste a snippet by hand.
	 *
	 * Written as PHP, not JSON: wp-content/ is web-reachable, and a .json here
	 * would serve the Redis password to anyone who guessed the filename. A PHP
	 * file with an ABSPATH guard returns nothing when requested directly.
	 *
	 * @param array<string,mixed> $opts Effective settings to persist.
	 */
	public static function write_sidecar( array $opts ): bool {
		$fs = self::fs();
		if ( ! $fs ) {
			return false;
		}

		$payload = array();
		foreach ( self::SIDECAR_KEYS as $key ) {
			if ( array_key_exists( $key, $opts ) ) {
				$payload[ $key ] = $opts[ $key ];
			}
		}

		$body = "<?php\n"
			. "/**\n"
			. " * xSpeed object-cache configuration.\n"
			. " *\n"
			. " * Written by xSpeed because wp-config.php is not writable on this host.\n"
			. " * The drop-in reads this before WordPress loads. Edit the Object Cache\n"
			. " * panel rather than this file -- it is rewritten on every save.\n"
			. " */\n"
			. "defined( 'ABSPATH' ) || exit;\n\n"
			. 'return ' . var_export( $payload, true ) . ";\n";

		/*
		 * Write to a temp file and rename() into place. The drop-in `include`s
		 * this file BEFORE WordPress loads, so a reader that catches a
		 * half-written copy gets a PHP parse error -- a white screen on every
		 * request, not a degraded cache. rename() within the same directory is
		 * atomic on every filesystem WordPress supports, so a reader sees
		 * either the whole old file or the whole new one.
		 */
		$path = self::sidecar_path();
		$tmp  = $path . '.' . wp_generate_password( 8, false ) . '.tmp';

		if ( ! $fs->put_contents( $tmp, $body, FS_CHMOD_FILE ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- WP_Filesystem has no atomic move; rename() is the whole point here.
		if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is reported by the return value.
			$fs->delete( $tmp );
			return false;
		}

		/*
		 * Managed hosts -- the ones this sidecar exists for -- often run
		 * opcache with validate_timestamps off, where `include` would keep
		 * returning the previously compiled array however many times we
		 * rewrite the file. That is the exact panel-says-one-thing,
		 * runtime-does-another failure this change exists to remove.
		 */
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- opcache may be disabled or restricted; nothing to do either way.
		}

		self::forget_sidecar();
		return true;
	}

	/**
	 * Remove the sidecar. Called when wp-config.php becomes writable again, so
	 * two sources can never disagree about the same setting.
	 */
	public static function delete_sidecar(): bool {
		$path = self::sidecar_path();
		if ( ! file_exists( $path ) ) {
			return true;
		}
		$fs = self::fs();
		$ok = $fs ? (bool) $fs->delete( $path ) : false;
		if ( $ok ) {
			self::forget_sidecar();
		}
		return $ok;
	}

	/**
	 * Settings the sidecar carries. Mirrors the fields wp_config_block()
	 * emits, so the two storage paths describe the same configuration.
	 *
	 * Every field the drop-in looks up in the sidecar has to be here. A field
	 * left out is saved in the option row, which the drop-in cannot read, so
	 * the panel showed the saved read timeout while Redis ran on the default
	 * one (QA round 4 on #989). ObjectCacheConstantParityTest holds the two
	 * lists together.
	 */
	private const SIDECAR_KEYS = array(
		'backend',
		'redis_host',
		'redis_port',
		'redis_user',
		'redis_password',
		'redis_database',
		'memcached_host',
		'memcached_port',
		'key_prefix',
		'connection_timeout',
		'read_timeout',
		'persistent',
		'redis_scheme',
		'redis_tls_verify',
		'redis_tls_ca',
		'redis_tls_cert',
		'redis_tls_key',
		'redis_topology',
		'redis_servers',
		'redis_sentinel_service',
		'redis_client',
		'maxttl',
		'serializer',
	);

	/**
	 * True when a sidecar exists but lacks a field SIDECAR_KEYS lists, as one
	 * written by a version that did not store the read timeout does.
	 */
	public static function sidecar_missing_fields(): bool {
		$sidecar = self::read_sidecar();
		if ( array() === $sidecar ) {
			return false;
		}
		return array() !== array_diff( self::SIDECAR_KEYS, array_keys( $sidecar ) );
	}

	/** Memoized sidecar contents; null until first read. */
	private static $sidecar_cache = null;

	/** Forget the memoized sidecar. */
	public static function forget_sidecar(): void {
		self::$sidecar_cache = null;
	}

	/**
	 * Read the sidecar, or an empty array when there is none.
	 *
	 * @return array<string,mixed>
	 */
	public static function read_sidecar(): array {
		if ( null !== self::$sidecar_cache ) {
			return self::$sidecar_cache;
		}
		$path = self::sidecar_path();
		if ( ! file_exists( $path ) || ! is_readable( $path ) ) {
			self::$sidecar_cache = array();
			return self::$sidecar_cache;
		}
		$data = include $path;
		self::$sidecar_cache = is_array( $data ) ? $data : array();
		return self::$sidecar_cache;
	}

	/**
	 * Host and port of the first server in a `$memcached_servers` global.
	 *
	 * Memcached has no constant convention the way Redis has WP_REDIS_*; this
	 * global IS the convention, and hosts write it in two shapes:
	 *
	 *     array( array( 'host', 11211 ) )              // W3TC pair form
	 *     array( 'default' => array( 'host:11211' ) )  // Memcached Object Cache
	 *
	 * Reading only the first left the second taking the whole "host:port"
	 * string as the hostname, or missing it entirely because its bucket is
	 * keyed `default` rather than 0.
	 *
	 * The drop-in carries `xspeed_oc_first_memcached_server()`, which must
	 * behave identically -- it loads before WordPress and cannot call this
	 * class. ObjectCacheConstantParityTest holds the two together. (#398)
	 *
	 * @param mixed $servers The global's value, unvalidated.
	 * @return array{0:?string,1:?int}|null Host and port, either possibly null.
	 */
	public static function first_memcached_server( $servers ): ?array {
		if ( ! is_array( $servers ) || array() === $servers ) {
			return null;
		}

		$bucket = array_key_exists( 0, $servers ) ? $servers[0] : reset( $servers );

		/*
		 * A bucket is EITHER a [host, port] pair or a list of server entries.
		 * Telling them apart by shape, not by nesting depth: descending into
		 * `array( 'mc.example', 11211 )` yields the host string and drops the
		 * port on the floor, which is the commonest form there is.
		 */
		$entry = $bucket;
		if ( is_array( $bucket ) && isset( $bucket[0] ) && is_array( $bucket[0] ) ) {
			$entry = $bucket[0];
		}

		if ( is_array( $entry ) ) {
			$host = isset( $entry[0] ) && ! is_array( $entry[0] ) ? (string) $entry[0] : null;
			$port = isset( $entry[1] ) && ! is_array( $entry[1] ) ? (int) $entry[1] : null;
			// A single-element list, array( 'host:port' ), is the keyed form's
			// bucket rather than a pair -- fall through to the string parser.
			if ( null !== $host && null === $port && is_string( $entry[0] ) && false !== strpos( $entry[0], ':' ) ) {
				$entry = $entry[0];
			} else {
				return ( null === $host && null === $port ) ? null : array( $host, $port );
			}
		}

		if ( ! is_string( $entry ) || '' === $entry ) {
			return null;
		}

		// "host:port", or a bare host. Split only the LAST colon, and only when
		// what follows is numeric -- a unix socket path is a host with no port.
		$at = strrpos( $entry, ':' );
		if ( false !== $at && ctype_digit( substr( $entry, $at + 1 ) ) ) {
			return array( substr( $entry, 0, $at ), (int) substr( $entry, $at + 1 ) );
		}
		return array( $entry, null );
	}

	/**
	 * Names of the constants xSpeed itself wrote into wp-config.php.
	 *
	 * Ownership is decided by LOCATION, not by name. Our block is fenced by
	 * CONFIG_BEGIN / CONFIG_END, so a define inside it is one we wrote and a
	 * define anywhere else belongs to the host -- even when both are called
	 * `XSPEED_OC_HOST`, which is exactly what a user pasting our own snippet
	 * by hand produces.
	 *
	 * Judging by prefix instead is what made the panel treat xSpeed's own
	 * values as host-pinned: the field locked, the "manage this here" control
	 * could not unlock it, and Revert handed the field back to our snapshot
	 * rather than to the host. (#398)
	 *
	 * @return string[] Constant names, empty when the block is absent.
	 */

	public static function our_constants(): array {
		if ( null !== self::$our_constants_cache ) {
			return self::$our_constants_cache;
		}
		$cache = array();

		$wp_config = ABSPATH . 'wp-config.php';
		if ( ! file_exists( $wp_config ) || ! is_readable( $wp_config ) ) {
			self::$our_constants_cache = $cache;
			return $cache;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own block; WP_Filesystem is not always initialised on the read path.
		$config = (string) @file_get_contents( $wp_config ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable wp-config just means "we own nothing".
		if ( '' === $config ) {
			self::$our_constants_cache = $cache;
			return $cache;
		}

		$pattern = '/' . preg_quote( self::CONFIG_BEGIN, '/' ) . '(.*?)' . preg_quote( self::CONFIG_END, '/' ) . '/s';
		if ( ! preg_match( $pattern, $config, $m ) ) {
			self::$our_constants_cache = $cache;
			return $cache;
		}
		if ( preg_match_all( "/define\\(\\s*'([A-Z0-9_]+)'/", $m[1], $names ) ) {
			$cache = $names[1];
		}
		self::$our_constants_cache = $cache;
		return $cache;
	}

	/**
	 * Memoized result of our_constants(); null until the block is first read.
	 *
	 * @var string[]|null
	 */
	private static $our_constants_cache = null;

	/**
	 * Forget the memoized block scan. Every write that changes the block must
	 * call this, or the same request keeps answering from the pre-write copy.
	 */
	public static function forget_our_constants(): void {
		self::$our_constants_cache = null;
	}

	public static function write_wp_config( array $opts, array $force = array() ): bool {
		$fs = self::fs();
		$wp_config = ABSPATH . 'wp-config.php';
		if ( ! $fs || ! file_exists( $wp_config ) || ! $fs->is_writable( $wp_config ) ) {
			/*
			 * wp-config.php is read-only on several managed hosts. Fall back to
			 * a sidecar in wp-content/ -- writable wherever the drop-in itself
			 * could be installed, so the panel keeps working instead of telling
			 * the user to paste a snippet by hand. (#398)
			 */
			return self::write_sidecar( $opts );
		}


		$config = $fs->get_contents( $wp_config );
		if ( ! is_string( $config ) ) {
			return false;
		}

		$block = self::wp_config_block( $opts, $force );

		// Replace an existing xSpeed block if present, else insert after <?php.
		// IMPORTANT: $block is inserted via preg_replace_callback returning it
		// VERBATIM — never as a preg_replace replacement string. In a
		// replacement string, `\` and `$` are special (backref escapes), so a
		// constant value ending in a backslash (e.g. a Redis password or key
		// prefix like "secret\") or containing "$1" would corrupt the output:
		// esc()'s "secret\\" collapses back to "secret\", producing
		// 'secret\' ) — a PHP parse error that white-screens the whole site.
		// The callback form treats $block as literal text. (FBS-82111 Bug 1)
		$pattern = '/' . preg_quote( self::CONFIG_BEGIN, '/' ) . '.*?' . preg_quote( self::CONFIG_END, '/' ) . "\s*/s";
		if ( preg_match( '/' . preg_quote( self::CONFIG_BEGIN, '/' ) . '(.*?)' . preg_quote( self::CONFIG_END, '/' ) . '/s', $config, $existing ) ) {
			self::remember_host_lines( $existing[1] );
		}
		if ( preg_match( $pattern, $config ) ) {
			$config = preg_replace_callback(
				$pattern,
				static function () use ( $block ) {
					return $block;
				},
				$config,
				1
			);
		} else {
			$config = preg_replace_callback(
				'/(<\?php)/',
				static function ( $m ) use ( $block ) {
					return $m[1] . "\n" . $block;
				},
				$config,
				1
			);
		}

		$written = (bool) $fs->put_contents( $wp_config, $config, FS_CHMOD_FILE );
		if ( $written ) {
			self::$written_settings = $opts;
			self::remember_written_block( $block );
			self::invalidate_compiled( $wp_config );
			// The block just changed; a memoized scan from earlier in this
			// request would still name the previous set. (#398)
			self::forget_our_constants();

			// Only NOW is the block durable, so only now is a sidecar left
			// from an earlier read-only spell safely redundant. Deleting it
			// before the write -- is_writable() is not a promise the write
			// lands; get_contents() can fail, and put_contents() can fail on a
			// full disk or an SELinux denial -- would drop the live config and
			// leave the site on built-in defaults.
			//
			// A sidecar outranks our block, so one that cannot be deleted
			// gets the same settings instead of holding the old ones.
			if ( ! self::delete_sidecar() ) {
				self::write_sidecar( $opts );
			}
		}
		return $written;
	}

	/**
	 * The settings our block was last rewritten with in this request, or null.
	 *
	 * PHP defined our constants when wp-config.php loaded and cannot define
	 * them again, so for the rest of this request they still hold the values
	 * from before the write. Reading those back made a save answer with the
	 * old port and an Enable straight after it connect with the old port,
	 * although the block already held the new one. (#1027)
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $written_settings = null;

	/**
	 * What our block holds after a rewrite in this request, empty when it
	 * has not been rewritten. The next request defines these values.
	 *
	 * @return array<string,mixed>
	 */
	public static function written_settings(): array {
		return self::$written_settings ?? array();
	}

	/**
	 * Strip our wp-config block. Returns true if the block is gone afterward.
	 */
	public static function remove_wp_config(): bool {
		$fs = self::fs();
		$wp_config = ABSPATH . 'wp-config.php';
		if ( ! $fs || ! file_exists( $wp_config ) ) {
			return true;
		}
		if ( ! $fs->is_writable( $wp_config ) ) {
			return false;
		}
		$config = $fs->get_contents( $wp_config );
		if ( ! is_string( $config ) ) {
			return false;
		}
		$pattern = '/' . preg_quote( self::CONFIG_BEGIN, '/' ) . '(.*?)' . preg_quote( self::CONFIG_END, '/' ) . "\s*/s";
		$config  = preg_replace_callback(
			$pattern,
			static function ( $m ) {
				$kept = self::lines_to_keep( $m[1] );
				// Verbatim, never as a replacement string: a password ending
				// in a backslash would otherwise change. (FBS-82111 Bug 1)
				return empty( $kept ) ? '' : self::KEPT_COMMENT . "\n" . implode( "\n", $kept ) . "\n";
			},
			$config
		);
		$removed = (bool) $fs->put_contents( $wp_config, $config, FS_CHMOD_FILE );
		if ( $removed ) {
			self::$written_settings = null;
			if ( function_exists( 'delete_option' ) ) {
				delete_option( self::WRITTEN_LINES_OPTION );
				delete_option( self::HOST_LINES_OPTION );
			}
			if ( function_exists( 'is_multisite' ) && is_multisite() ) {
				delete_site_option( self::WRITTEN_LINES_OPTION );
				delete_site_option( self::HOST_LINES_OPTION );
			}
			self::invalidate_compiled( $wp_config );
			// A scan from earlier in this request would still name the
			// constants we just deleted, so origins() would report a field as
			// ours -- editable -- when a host define is now the only source
			// and the field should read as pinned.
			self::forget_our_constants();
		}
		return $removed;
	}

	/** Heads the defines a disable left in wp-config.php. */
	private const KEPT_COMMENT = '/* Object cache settings xSpeed did not write; kept when its object cache was turned off. */';

	/** Constants in our block and the setting each one mirrors. */
	private const BLOCK_FIELDS = array(
		'XSPEED_OC_BACKEND'      => 'backend',
		'XSPEED_OC_HOST'         => 'redis_host',
		'XSPEED_OC_PORT'         => 'redis_port',
		'XSPEED_OC_MC_HOST'      => 'memcached_host',
		'XSPEED_OC_MC_PORT'      => 'memcached_port',
		'XSPEED_OC_USER'         => 'redis_user',
		'XSPEED_OC_PASSWORD'     => 'redis_password',
		'XSPEED_OC_DATABASE'     => 'redis_database',
		'XSPEED_OC_TIMEOUT'      => 'connection_timeout',
		'XSPEED_OC_READ_TIMEOUT' => 'read_timeout',
		'XSPEED_OC_PERSISTENT'   => 'persistent',
		'XSPEED_OC_SALT'         => 'key_prefix',
		'XSPEED_OC_SCHEME'       => 'redis_scheme',
		'XSPEED_OC_TLS_VERIFY'   => 'redis_tls_verify',
		'XSPEED_OC_TLS_CA'       => 'redis_tls_ca',
		'XSPEED_OC_TLS_CERT'     => 'redis_tls_cert',
		'XSPEED_OC_TLS_KEY'      => 'redis_tls_key',
		'XSPEED_OC_TOPOLOGY'     => 'redis_topology',
		'XSPEED_OC_SERVERS'      => 'redis_servers',
		'XSPEED_OC_SENTINEL'     => 'redis_sentinel_service',
		'XSPEED_OC_CLIENT'       => 'redis_client',
		'XSPEED_OC_MAXTTL'       => 'maxttl',
		'XSPEED_OC_SERIALIZER'   => 'serializer',
	);

	/**
	 * The statements in our block that a disable must leave in place.
	 *
	 * xSpeed only ever writes values it holds in its settings, so a define
	 * whose value is not there came from somewhere else: a host such as
	 * xCloud writes its Redis host, user and password into this block
	 * itself. Deleting those on disable lost the credentials for good, and
	 * a later enable had nothing to connect with. Such a define is kept, so
	 * a disable never removes a value xSpeed could not write back. (#978)
	 *
	 * Only a line xSpeed itself writes for the current settings is dropped:
	 * the same bytes define_line() builds, alone on its line. Everything
	 * else is kept as written, even when PHP reads the same value from it:
	 * double quotes, other spacing, a comment, an expression, two
	 * statements on one line, or a number not in plain decimal. Comparing
	 * the values PHP would read deleted a host's "127.0.0.1" when the
	 * setting was 127.0.0.1 (QA round 2 on #993), and before that a host's
	 * 010 when 10 was saved (QA round 2 on #989).
	 *
	 * @param string $block Text between our markers.
	 * @return string[] Statements to keep, as written, with their comments.
	 */
	public static function lines_to_keep( string $block ): array {
		$ours  = self::lines_xspeed_writes();
		$lines = preg_split( '/\R/', $block );
		$kept  = array();
		$written = self::written_line_hashes();
		$host    = self::host_line_hashes();
		foreach ( self::block_statements( $block, function_exists( 'token_get_all' ) ) as $statement ) {
			if ( in_array( self::line_hash( $statement['text'] ), $host, true ) || ! self::is_our_define( $statement, $ours, $lines, $written ) ) {
				$kept[] = $statement['text'];
			}
		}
		return $kept;
	}

	/**
	 * Every define line xSpeed would write for the stored settings, for
	 * either backend.
	 *
	 * @return string[]
	 */
	private static function lines_xspeed_writes(): array {
		$lines = self::lines_for_row( class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ? Settings_Manager::stored_row( 'object-cache' ) : array() );
		// wp-config.php is one file for the network, and any site's settings
		// may be the ones that wrote it. A block written before xSpeed
		// recorded its lines (1.4.10) has no record to match, so a Disable
		// kept the other site's lines, Redis password included, as the
		// host's: the main site's on a subsite, and a subsite's on the main
		// site (#1080). stored_row() reads the option directly, so the
		// switch reads that site's row. Only Disable runs this.
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'switch_to_blog' ) && class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ) {
			$current = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
			$sites   = function_exists( 'get_sites' )
				? array_map( 'intval', (array) get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) )
				: array( (int) get_main_site_id() );
			foreach ( $sites as $site_id ) {
				if ( $site_id === $current ) {
					continue;
				}
				switch_to_blog( $site_id );
				try {
					$row = Settings_Manager::stored_row( 'object-cache' );
					if ( array() !== $row ) {
						$lines = array_merge( $lines, self::lines_for_row( $row ) );
					}
				} finally {
					restore_current_blog();
				}
			}
			$lines = array_values( array_unique( $lines ) );
		}
		return $lines;
	}

	/**
	 * The block lines xSpeed would write for one settings row.
	 *
	 * @param array $row The object-cache settings row as stored.
	 * @return string[]
	 */
	private static function lines_for_row( array $row ): array {
		$module = Module_Registry::get( 'object-cache' );
		$opts   = $row;
		foreach ( $module ? $module->settings_schema() : array() as $field => $spec ) {
			if ( ! array_key_exists( $field, $opts ) && is_array( $spec ) && array_key_exists( 'default', $spec ) ) {
				$opts[ $field ] = $spec['default'];
			}
		}
		/*
		 * The salt by the rule a write uses (effective_salt()), so a blank
		 * prefix on a site with WP_CACHE_KEY_SALT names that salt. Deriving
		 * it here instead kept the XSPEED_OC_SALT line xSpeed had written from
		 * WP_CACHE_KEY_SALT, and the kept define then pinned the prefix as if
		 * the host had set it. The derived salt still counts: it is what a
		 * write produced before WP_CACHE_KEY_SALT was defined. (#1033)
		 */
		// Each derived salt counts, the 14-character one of before #1181
		// and the short one written since.
		$rule  = self::salt_rule( $opts, false );
		$salts = array_unique( array( $rule, self::short_salt( $rule ), self::legacy_derived_salt(), self::derive_salt() ) );
		$lines = array();
		foreach ( array_keys( self::BLOCK_FIELDS ) as $name ) {
			foreach ( 'XSPEED_OC_SALT' === $name ? $salts : array( null ) as $salt ) {
				$line = self::define_line( $name, $opts, $salt );
				if ( null !== $line ) {
					$lines[] = $line;
				}
			}
		}
		return $lines;
	}

	/** Option holding a keyed hash of each line our last block write put in wp-config.php. */
	private const WRITTEN_LINES_OPTION = 'xspeed_oc_written_lines';

	/**
	 * Keyed hash of one block line. A line can hold the Redis password, so
	 * the option keeps only this, never the line.
	 */
	private static function line_hash( string $line ): string {
		return hash_hmac( 'sha256', $line, function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : 'xspeed-oc' );
	}

	/**
	 * Remember which lines a block write put in wp-config.php.
	 *
	 * The settings can change while our block cannot: with wp-config.php
	 * read-only a save goes to the sidecar, so the block keeps the old
	 * XSPEED_OC_PORT. Disable compared the block only with the current
	 * settings and kept that line as the host's. With this record it knows
	 * the line is still one xSpeed wrote. (#1033)
	 *
	 * @param string $block The block as written, markers included.
	 */
	private static function remember_written_block( string $block ): void {
		if ( ! function_exists( 'update_option' ) ) {
			return;
		}
		$hashes = array();
		$host   = self::host_line_hashes();
		foreach ( preg_split( '/\R/', $block ) as $line ) {
			if ( 0 === strpos( $line, 'define(' ) && ! in_array( self::line_hash( $line ), $host, true ) ) {
				$hashes[] = self::line_hash( $line );
			}
		}
		// wp-config.php is one file for the whole network, so its record is
		// too: a Disable on another site read only its own blog's record and
		// kept the lines, Redis password included, as the host's (#1080).
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			update_site_option( self::WRITTEN_LINES_OPTION, $hashes );
			return;
		}
		update_option( self::WRITTEN_LINES_OPTION, $hashes, false );
	}

	/**
	 * Hashes of the lines our last block write put in wp-config.php.
	 *
	 * @return string[]
	 */
	private static function written_line_hashes(): array {
		$hashes = function_exists( 'get_option' ) ? get_option( self::WRITTEN_LINES_OPTION, array() ) : array();
		$hashes = is_array( $hashes ) ? $hashes : array();
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			// The network record, plus a blog's own from before #1080.
			$network = get_site_option( self::WRITTEN_LINES_OPTION, array() );
			$hashes  = array_merge( $hashes, is_array( $network ) ? $network : array() );
		}
		return array_values( array_unique( array_filter( $hashes, 'is_string' ) ) );
	}

	/** Option holding a keyed hash of each line someone else wrote into our block. */
	private const HOST_LINES_OPTION = 'xspeed_oc_host_lines';

	/**
	 * Record the define lines a host wrote into our block before xSpeed
	 * rewrites it.
	 *
	 * An Enable with no settings of its own reads the host's values back
	 * from those defines and writes the same bytes, so after the rewrite
	 * the host's XSPEED_OC_PASSWORD line looked like one xSpeed wrote, both
	 * to the written record and to the settings row, and Disable deleted
	 * it; the next Enable had no password (#1130). A line counts as the
	 * host's when it is in the block before the write and xSpeed did not
	 * write it: it is not in the written record, or there is no record and
	 * xSpeed's object cache is not running (a block the host wrote before
	 * the first Enable). A block from before the record existed, with
	 * xSpeed's drop-in in place, is left to the settings match as before.
	 *
	 * @param string $old Text between our markers, as it is now.
	 */
	private static function remember_host_lines( string $old ): void {
		if ( ! function_exists( 'update_option' ) ) {
			return;
		}
		$written    = self::written_line_hashes();
		$has_record = array() !== $written;
		if ( ! $has_record && self::is_our_dropin_present() ) {
			return;
		}
		$host  = self::host_line_hashes();
		$lines = preg_split( '/\R/', $old );
		foreach ( self::block_statements( $old, function_exists( 'token_get_all' ) ) as $statement ) {
			$hash = self::line_hash( $statement['text'] );
			if ( in_array( $hash, $written, true ) || ! in_array( $statement['text'], $lines, true ) ) {
				// Ours, or not a whole line: lines_to_keep() keeps a
				// statement that shares a line or carries a comment anyway.
				continue;
			}
			$host[] = $hash;
		}
		$host = array_values( array_unique( $host ) );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			update_site_option( self::HOST_LINES_OPTION, $host );
			return;
		}
		update_option( self::HOST_LINES_OPTION, $host, false );
	}

	/**
	 * Hashes of the lines a host wrote into our block.
	 *
	 * @return string[]
	 */
	private static function host_line_hashes(): array {
		$hashes = ( function_exists( 'is_multisite' ) && is_multisite() )
			? get_site_option( self::HOST_LINES_OPTION, array() )
			: ( function_exists( 'get_option' ) ? get_option( self::HOST_LINES_OPTION, array() ) : array() );
		return is_array( $hashes ) ? array_values( array_filter( $hashes, 'is_string' ) ) : array();
	}

	/**
	 * Add a site's block lines to the written record before its row goes
	 * with the site.
	 *
	 * Disable reads every site's row to know which lines xSpeed wrote. A
	 * subsite that enabled the cache on 1.4.10, before the record existed,
	 * and was deleted later, left PORT, PASSWORD and DATABASE in
	 * wp-config.php as if the host had written them (#1130, from #1080).
	 * Runs on wp_uninitialize_site, while the site's options still exist.
	 *
	 * @param \WP_Site|object $site The site being deleted.
	 */
	public static function remember_deleted_site_lines( $site ): void {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() || ! is_object( $site ) || ! isset( $site->blog_id ) || ! class_exists( __NAMESPACE__ . '\\Settings_Manager' ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		try {
			$row = Settings_Manager::stored_row( 'object-cache' );
		} finally {
			restore_current_blog();
		}
		if ( array() === $row ) {
			return;
		}
		$host    = self::host_line_hashes();
		$network = get_site_option( self::WRITTEN_LINES_OPTION, array() );
		$network = is_array( $network ) ? $network : array();
		foreach ( self::lines_for_row( $row ) as $line ) {
			$hash = self::line_hash( $line );
			if ( ! in_array( $hash, $host, true ) ) {
				$network[] = $hash;
			}
		}
		update_site_option( self::WRITTEN_LINES_OPTION, array_values( array_unique( $network ) ) );
	}

	/**
	 * Split our block into statements, each with the comments on its lines.
	 *
	 * With the tokenizer a statement ends at a `;` or a closing brace outside
	 * any bracket. A comment after it on the same line belongs to it, and so
	 * do comment lines just before it. Without the tokenizer each non-blank
	 * line is one statement.
	 *
	 * @param string $block  Text between our markers.
	 * @param bool   $tokens Whether token_get_all() can be used.
	 * @return array<int,array{text:string,comment:bool}>
	 */
	private static function block_statements( string $block, bool $tokens ): array {
		$out = array();
		if ( ! $tokens ) {
			foreach ( preg_split( '/\R/', $block ) as $line ) {
				$line = trim( $line );
				if ( '' === $line ) {
					continue;
				}
				$out[] = array(
					'text'    => $line,
					'comment' => false,
				);
			}
			return $out;
		}

		$text    = '';
		$code    = array(); // Tokens other than whitespace and comments.
		$comment = false;
		$depth   = 0;
		$tail    = false; // The statement ended; comments on its line still join it.
		$flush   = static function () use ( &$out, &$text, &$code, &$comment ): void {
			// Comments with no statement after them are dropped with the block.
			if ( ! empty( $code ) ) {
				$out[] = array(
					'text'    => trim( $text ),
					'comment' => $comment,
				);
			}
			$text    = '';
			$code    = array();
			$comment = false;
		};
		foreach ( array_slice( token_get_all( "<?php\n" . $block ), 1 ) as $token ) {
			$id    = is_array( $token ) ? $token[0] : null;
			$chars = is_array( $token ) ? $token[1] : $token;
			$is_ws = T_WHITESPACE === $id;
			$is_cm = T_COMMENT === $id || T_DOC_COMMENT === $id;
			if ( $tail ) {
				if ( $is_ws && false === strpos( $chars, "\n" ) ) {
					$text .= $chars;
					continue;
				}
				if ( $is_cm ) {
					$text   .= $chars;
					$comment = true;
					// PHP 7 keeps the newline inside a `//` comment.
					if ( "\n" === substr( $chars, -1 ) ) {
						$tail = false;
						$flush();
					}
					continue;
				}
				$tail = false;
				$flush();
			}
			$text .= $chars;
			if ( $is_ws ) {
				continue;
			}
			if ( $is_cm ) {
				$comment = true;
				continue;
			}
			$code[] = $token;
			if ( '(' === $chars || '[' === $chars || '{' === $chars || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
				++$depth;
			} elseif ( ')' === $chars || ']' === $chars || '}' === $chars ) {
				$depth = max( 0, $depth - 1 );
				$tail  = '}' === $chars && 0 === $depth;
			} elseif ( ';' === $chars && 0 === $depth ) {
				$tail = true;
			}
		}
		$flush();
		return $out;
	}

	/**
	 * Whether a statement is a line xSpeed wrote from the current settings.
	 *
	 * It must also be a whole line of the block: xSpeed writes one define
	 * per line, so one that shares its line was edited by someone else.
	 *
	 * @param array    $statement From block_statements().
	 * @param string[] $ours      From lines_xspeed_writes().
	 * @param string[] $lines     The block's lines, as written.
	 * @param string[] $written   From written_line_hashes().
	 */
	private static function is_our_define( array $statement, array $ours, array $lines, array $written = array() ): bool {
		return ! $statement['comment']
			&& ( in_array( $statement['text'], $ours, true ) || in_array( self::line_hash( $statement['text'] ), $written, true ) )
			&& in_array( $statement['text'], $lines, true );
	}

	/**
	 * The exact line wp_config_block() writes for one of our constants, or
	 * null when it writes none (no Redis user or password).
	 *
	 * Disable compares the block with these lines, so the two must never
	 * drift apart: build every line here.
	 *
	 * @param string      $name One of the BLOCK_FIELDS constants.
	 * @param array       $opts Settings array.
	 * @param string|null $salt Salt to write; null derives it as an enable does.
	 */
	private static function define_line( string $name, array $opts, ?string $salt = null ): ?string {
		switch ( $name ) {
			case 'XSPEED_OC_BACKEND':
				$value = "'" . self::esc( (string) ( $opts['backend'] ?? 'redis' ) ) . "'";
				break;
			case 'XSPEED_OC_HOST':
			case 'XSPEED_OC_MC_HOST':
				$value = "'" . self::esc( self::str( $opts, self::BLOCK_FIELDS[ $name ], '127.0.0.1' ) ) . "'";
				break;
			case 'XSPEED_OC_PORT':
				$value = (string) self::int( $opts, 'redis_port', 6379 );
				break;
			case 'XSPEED_OC_MC_PORT':
				$value = (string) self::int( $opts, 'memcached_port', 11211 );
				break;
			case 'XSPEED_OC_USER':
			case 'XSPEED_OC_PASSWORD':
				$text = self::str( $opts, self::BLOCK_FIELDS[ $name ], '' );
				if ( '' === $text ) {
					return null;
				}
				$value = "'" . self::esc( $text ) . "'";
				break;
			case 'XSPEED_OC_DATABASE':
				$value = (string) self::int( $opts, 'redis_database', 0 );
				break;
			case 'XSPEED_OC_TIMEOUT':
				$value = (string) self::int( $opts, 'connection_timeout', 1 );
				break;
			case 'XSPEED_OC_READ_TIMEOUT':
				$value = (string) self::int( $opts, 'read_timeout', 1 );
				break;
			case 'XSPEED_OC_PERSISTENT':
				$value = ! empty( $opts['persistent'] ) ? 'true' : 'false';
				break;
			case 'XSPEED_OC_SALT':
				$value = "'" . self::esc( $salt ?? self::salt_to_write( $opts ) ) . "'";
				break;
			// TLS and topology lines are written only when they differ from
			// the default, so a single server's block stays as it was.
			case 'XSPEED_OC_SCHEME':
				if ( 'tls' !== self::str( $opts, 'redis_scheme', 'tcp' ) ) {
					return null;
				}
				$value = "'tls'";
				break;
			case 'XSPEED_OC_TLS_VERIFY':
				if ( ! array_key_exists( 'redis_tls_verify', $opts ) || ! empty( $opts['redis_tls_verify'] ) ) {
					return null;
				}
				$value = 'false';
				break;
			case 'XSPEED_OC_TOPOLOGY':
				$mode = self::topology( $opts );
				if ( 'standalone' === $mode ) {
					return null;
				}
				$value = "'" . $mode . "'";
				break;
			case 'XSPEED_OC_CLIENT':
				$client = self::str( $opts, 'redis_client', 'auto' );
				if ( 'auto' === $client || ! in_array( $client, Redis_Topology::CLIENTS, true ) ) {
					return null;
				}
				$value = "'" . $client . "'";
				break;
			// Memory settings (#935), written only when they differ from
			// the default the drop-in already runs with.
			case 'XSPEED_OC_MAXTTL':
				$maxttl = max( 0, self::int( $opts, 'maxttl', self::DEFAULT_MAXTTL ) );
				if ( self::DEFAULT_MAXTTL === $maxttl ) {
					return null;
				}
				$value = (string) $maxttl;
				break;
			case 'XSPEED_OC_SERIALIZER':
				if ( 'igbinary' !== self::str( $opts, 'serializer', 'php' ) ) {
					return null;
				}
				$value = "'igbinary'";
				break;
			case 'XSPEED_OC_TLS_CA':
			case 'XSPEED_OC_TLS_CERT':
			case 'XSPEED_OC_TLS_KEY':
			case 'XSPEED_OC_SERVERS':
			case 'XSPEED_OC_SENTINEL':
				$text = self::str( $opts, self::BLOCK_FIELDS[ $name ], '' );
				if ( '' === $text || ( 'XSPEED_OC_SENTINEL' === $name && 'mymaster' === $text ) ) {
					return null;
				}
				if ( 'XSPEED_OC_SERVERS' === $name ) {
					// One line in wp-config.php: newlines become commas.
					$text = implode( ',', array_filter( array_map( 'trim', (array) preg_split( '/[\s,]+/', $text ) ) ) );
				}
				$value = "'" . self::esc( $text ) . "'";
				break;
			default:
				return null;
		}
		return "define( '" . $name . "', " . $value . ' );';
	}

	/**
	 * The marker-wrapped constants block written into wp-config.php. Uses
	 * XSPEED_OC_* names (our drop-in reads these first, then falls back to
	 * WP_REDIS_* for interop).
	 */
	private static function wp_config_block( array $opts, array $force = array() ): string {
		// Fields the caller has decided we own, whatever pinned_elsewhere()
		// would otherwise say. Used when an admin saved an override: they were
		// told the host's define would stop applying, and this is the write
		// that makes that true. (#398)
		self::$force_fields = $force;
		$backend = (string) ( $opts['backend'] ?? 'redis' );
		$lines   = array( self::CONFIG_BEGIN );
		$lines[] = self::define_line( 'XSPEED_OC_BACKEND', $opts );

		if ( 'memcached' === $backend ) {
			// XSPEED_OC_MC_*, not the Redis pair: one shared name meant enabling
			// Redis overwrote the Memcached host/port. (#398)
			$names = array( 'XSPEED_OC_MC_HOST', 'XSPEED_OC_MC_PORT' );
		} else {
			$names = array( 'XSPEED_OC_HOST', 'XSPEED_OC_PORT', 'XSPEED_OC_USER', 'XSPEED_OC_PASSWORD', 'XSPEED_OC_DATABASE', 'XSPEED_OC_TIMEOUT', 'XSPEED_OC_READ_TIMEOUT', 'XSPEED_OC_PERSISTENT', 'XSPEED_OC_SCHEME', 'XSPEED_OC_TLS_VERIFY', 'XSPEED_OC_TLS_CA', 'XSPEED_OC_TLS_CERT', 'XSPEED_OC_TLS_KEY', 'XSPEED_OC_TOPOLOGY', 'XSPEED_OC_SERVERS', 'XSPEED_OC_SENTINEL', 'XSPEED_OC_CLIENT' );
		}
		// Both backends store values the same way. (#935)
		$names[] = 'XSPEED_OC_MAXTTL';
		$names[] = 'XSPEED_OC_SERIALIZER';
		// Always emit a salt (#390): a blank Cache Key Prefix derives a per-site
		// value rather than leaving keys unnamespaced, which collides when
		// several sites share one Redis/Memcached server.
		//
		// Unless a foreign define already owns it (#398). Emitting ours would
		// outrank the host's WP_REDIS_PREFIX, and on an ACL/namespaced Redis a
		// prefix that does not match the host's exactly means every write is
		// denied with NOPERM -- so a derived salt there is worse than none.
		// The host's define IS the namespace in that case, and it is already
		// non-empty, so the collision #390 closes cannot reopen.
		$names[] = 'XSPEED_OC_SALT';
		foreach ( $names as $name ) {
			$line = self::pinned_elsewhere( self::BLOCK_FIELDS[ $name ] ) ? null : self::define_line( $name, $opts );
			if ( null !== $line ) {
				$lines[] = $line;
			}
		}
		$lines[] = self::CONFIG_END;
		self::$force_fields = array();
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Fields the current block write owns outright. Set for the duration of one
	 * wp_config_block() call; see the $force parameter there.
	 *
	 * @var string[]
	 */
	private static array $force_fields = array();

	/**
	 * Is this field already pinned by a constant we are not about to write?
	 *
	 * Enable() resolves settings through Settings_Manager, so on a
	 * host-provisioned site those values came FROM wp-config in the first
	 * place -- typically WP_REDIS_*. Writing them back out under our own
	 * XSPEED_OC_* names, which outrank every alias, would freeze a snapshot:
	 * when the host later rotated the password, the site would keep
	 * authenticating with our stale copy and silently drop to a
	 * non-persistent cache. It would also re-emit a credential as a second
	 * plaintext literal, which is the thing sourcing it from a constant
	 * avoids. So leave the host's define alone and emit nothing for it. (#398)
	 */
	private static function pinned_elsewhere( string $field ): bool {
		if ( in_array( $field, self::$force_fields, true ) ) {
			return false;
		}
		if ( ! class_exists( '\\XSpeed\\Settings_Manager' ) ) {
			return false;
		}
		$module = \XSpeed\Module_Registry::get( 'object-cache' );
		if ( ! $module ) {
			return false;
		}

		// An admin who deliberately overrode this field asked us to shadow the
		// host's define -- they were told so in as many words before the field
		// unlocked. Protecting it here would silently drop their value on the
		// next enable, which is the same silent-no-op failure the whole
		// pinned-field contract exists to prevent. (#398)
		if ( \XSpeed\Settings_Manager::is_overridden( 'object-cache', $field ) ) {
			return false;
		}

		// Somebody else's define, anywhere in this field's list, is protected --
		// even when our own XSPEED_OC_* copy currently outranks it. Testing only
		// the WINNING constant made an override permanent in a subtler way: on
		// revert we rewrote our copy with the host's value, our copy still
		// outranked theirs, and a later rotation on their side was shadowed
		// forever. Emitting nothing for the field lets the host's define surface
		// again and keep surfacing. (#398)
		return null !== \XSpeed\Settings_Manager::foreign_constant( 'object-cache', $field );
	}

	/**
	 * Is our marker block present in wp-config.php?
	 *
	 * Public so a caller can tell "we already manage constants here" from
	 * "this site never enabled the object cache" -- rewriting the block is
	 * right in the first case and would be an unasked-for file edit in the
	 * second. (#398)
	 */
	public static function wp_config_has_our_block(): bool {
		return self::wp_config_has_block();
	}

	private static function wp_config_has_block(): bool {
		$wp_config = ABSPATH . 'wp-config.php';
		if ( ! file_exists( $wp_config ) ) {
			return false;
		}
		$fs = self::fs();
		if ( ! $fs ) {
			return false;
		}
		$config = $fs->get_contents( $wp_config );
		return is_string( $config ) && false !== strpos( $config, self::CONFIG_BEGIN );
	}

	/**
	 * Memcached config goes through $memcached_servers (handled by our drop-in's
	 * defaults), so a non-writable wp-config isn't necessarily fatal for it.
	 */
	private static function backend_uses_no_constants( array $opts ): bool {
		return false; // both backends currently rely on the constants block
	}

	/**
	 * Initialised WP_Filesystem handle, or null. Plugin Check-compliant access.
	 *
	 * Forces the 'direct' transport when PHP can write the WordPress tree
	 * itself. Without this, WP_Filesystem() can fall back to the FTP transport
	 * (no credentials in a non-interactive context) and fatal in
	 * ftp_fget(). We only need 'direct' — these writes target wp-config.php /
	 * wp-content, both owned by the PHP user on a normal install.
	 */
	/**
	 * Drop a file's compiled copy from OPcache after we rewrite or remove it.
	 *
	 * wp-config.php and object-cache.php are both compiled once and reused.
	 * With the default revalidate_freq of 2 seconds, and indefinitely where a
	 * host turns validate_timestamps off, requests right after a write still
	 * run the old code: the panel read "Off" and "Backend: unknown" just
	 * after a switch because the new block's constants were not defined yet,
	 * and the old drop-in was still the live cache. (#687)
	 *
	 * @param string $path Absolute file path.
	 */
	public static function invalidate_compiled( string $path ): void {
		if ( function_exists( 'wp_opcache_invalidate' ) ) {
			wp_opcache_invalidate( $path, true );
		} elseif ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- opcache may be disabled or restricted; nothing to do either way.
		}
	}

	/**
	 * The direct filesystem, for Object_Cache_Takeover's copies and deletes.
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	public static function filesystem() {
		return self::fs();
	}

	private static function fs() {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		// Pin the method to 'direct' for this call so a missing FTP/SSH config
		// can never trigger the credential-prompt / ftp_*() fatal path. Use a
		// closure on the filter so we don't permanently alter global behaviour.
		$force_direct = static function () {
			return 'direct';
		};
		add_filter( 'filesystem_method', $force_direct, 99 );
		$ok = WP_Filesystem();
		remove_filter( 'filesystem_method', $force_direct, 99 );

		if ( ! $ok || ! $wp_filesystem || 'direct' !== $wp_filesystem->method ) {
			return null;
		}
		return $wp_filesystem;
	}

	private static function sniff_drop_in_label( string $path ): string {
		$head = @file_get_contents( $path, false, null, 0, 2048 );
		if ( ! is_string( $head ) || '' === $head ) {
			return '';
		}
		// PluginName / Plugin Name in standard WP file header form.
		if ( preg_match( '#Plugin Name:\s*([^\r\n]+)#i', $head, $m ) ) {
			return trim( $m[1] );
		}
		// Many drop-ins just put their identity in a comment.
		if ( preg_match( '#\*\s*([A-Za-z][A-Za-z0-9 _\-]{2,40}(?:Cache|Redis|Memcached)[^\r\n]*)#i', $head, $m ) ) {
			return trim( $m[1] );
		}
		return basename( $path );
	}

	private static function str( array $opts, string $key, string $default ): string {
		return isset( $opts[ $key ] ) && '' !== $opts[ $key ] ? (string) $opts[ $key ] : $default;
	}

	private static function int( array $opts, string $key, int $default ): int {
		return isset( $opts[ $key ] ) && '' !== $opts[ $key ] ? (int) $opts[ $key ] : $default;
	}

	private static function esc( string $s ): string {
		return str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $s );
	}
}
