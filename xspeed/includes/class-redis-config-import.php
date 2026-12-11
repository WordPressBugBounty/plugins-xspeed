<?php
/**
 * Redis_Config_Import: read the Redis settings another object-cache plugin
 * left in wp-config.php, so a switch keeps the same server.
 *
 * Some object-cache plugins keep their whole connection in one array, the
 * `WP_REDIS_CONFIG` constant, or in the `OBJECTCACHE_CONFIG` environment
 * variable (JSON) that the plugin turns into that constant at boot, with an
 * optional `OBJECTCACHE_OVERRIDE` or `OBJECTCACHE_MERGE` constant on top.
 * xSpeed read none of it, so a site switched from such a plugin fell back to
 * 127.0.0.1:6379, database 0, no password, and failed with "Connection
 * refused" on any host that runs Redis anywhere else. (#936)
 *
 * The array is read, never written: the values seed the object-cache fields
 * that the site has not set itself, and the panel shows which keys were
 * carried over and which were not. The licence `token` is never read out.
 *
 * Sentinel, replication and TLS map to the topology fields (#1130). A
 * Cluster blocks the switch instead of being dropped: its clean-up would
 * reach one node only. (#938, #685)
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Redis_Config_Import {

	/** The constant that holds the array. */
	public const CONSTANT = 'WP_REDIS_CONFIG';

	/** The environment variable some hosts set instead, as JSON. */
	public const ENV = 'OBJECTCACHE_CONFIG';

	/**
	 * Keys that change only how the other plugin stores values, or features
	 * xSpeed does not have under that name. Listed back to the user so
	 * nothing is dropped without them seeing it. `token` is left out of the
	 * list on purpose: it is a licence key and is never shown.
	 */
	private const NOT_CARRIED = array(
		'compression',
		'prefetch',
		'split_alloptions',
		'queryttl',
		'async_flush',
		'analytics',
		'shared',
		'retries',
		'retry_interval',
		'backoff',
		'group_flush',
		'network_flush',
		'flush_network',
		'relay',
		'client',
		'strict',
		'global_groups',
		'non_persistent_groups',
		'non_prefetchable_groups',
		'debug',
		'save_commands',
		'updates',
		'logger',
		'log_levels',
		'tracer',
		'cache',
		'connector',
	);

	/** @var array|null|false Memo of read(); false means not read yet. */
	private static $read = false;

	/**
	 * The raw config this site defines, or null.
	 *
	 * @return array{config:array,from:string}|null `from` is constant|env.
	 */
	public static function read(): ?array {
		if ( false !== self::$read ) {
			return self::$read;
		}
		if ( defined( self::CONSTANT ) && is_array( constant( self::CONSTANT ) ) ) {
			return self::$read = array(
				'config' => (array) constant( self::CONSTANT ),
				'from'   => 'constant',
			);
		}
		$env    = getenv( self::ENV );
		$config = is_string( $env ) && '' !== $env
			? self::parse_env(
				$env,
				defined( 'OBJECTCACHE_OVERRIDE' ) && is_array( constant( 'OBJECTCACHE_OVERRIDE' ) ) ? (array) constant( 'OBJECTCACHE_OVERRIDE' ) : null,
				defined( 'OBJECTCACHE_MERGE' ) && is_array( constant( 'OBJECTCACHE_MERGE' ) ) ? (array) constant( 'OBJECTCACHE_MERGE' ) : null
			)
			: null;
		return self::$read = null === $config ? null : array(
			'config' => $config,
			'from'   => 'env',
		);
	}

	/** Forget the memo (tests, and after wp-config.php changes). */
	public static function reset(): void {
		self::$read = false;
	}

	/**
	 * Decode the environment JSON and apply the override or merge constant
	 * the way hosts document them: an override replaces values, a merge
	 * adds to lists. Only one of the two applies, the override first.
	 *
	 * @param string     $json     The environment variable.
	 * @param array|null $override OBJECTCACHE_OVERRIDE.
	 * @param array|null $merge    OBJECTCACHE_MERGE.
	 * @return array|null Null when the JSON is not an object.
	 */
	public static function parse_env( string $json, ?array $override = null, ?array $merge = null ): ?array {
		$config = json_decode( $json, true );
		if ( ! is_array( $config ) ) {
			return null;
		}
		if ( null !== $override ) {
			return self::combine( $config, $override, false );
		}
		if ( null !== $merge ) {
			return self::combine( $config, $merge, true );
		}
		return $config;
	}

	/**
	 * Recursive replace (or merge, which appends to lists) of $top onto $base.
	 *
	 * @param array $base   Values from the environment.
	 * @param array $top    Values from the constant.
	 * @param bool  $append Append to lists rather than replace them.
	 * @return array
	 */
	private static function combine( array $base, array $top, bool $append ): array {
		foreach ( $top as $key => $value ) {
			$current = $base[ $key ] ?? null;
			if ( ! is_array( $current ) || ! is_array( $value ) ) {
				$base[ $key ] = $value;
				continue;
			}
			$is_list = array_values( $current ) === $current;
			if ( $is_list ) {
				$base[ $key ] = $append ? array_merge( $current, array_values( $value ) ) : $value;
				continue;
			}
			$base[ $key ] = self::combine( $current, $value, $append );
		}
		return $base;
	}

	/**
	 * What the config maps to in xSpeed's object-cache settings.
	 *
	 * @param array    $config Raw config array.
	 * @param string[] $fields The object-cache schema's field names, so a
	 *                         setting xSpeed gains later (a read timeout)
	 *                         is mapped once the field exists.
	 * @return array{
	 *   settings: array<string,mixed>,
	 *   carried: string[],
	 *   not_carried: string[],
	 *   blockers: string[],
	 *   prefix: string
	 * }
	 */
	public static function map( array $config, array $fields ): array {
		$settings    = array( 'backend' => 'redis' );
		$carried     = array();
		$not_carried = array();
		$blockers    = array();

		$host   = '';
		$scheme = '';
		$port   = null;
		$db     = null;
		$user   = null;
		$pass   = null;

		// A URL comes first; the keys given beside it win, as they do for
		// the plugin that wrote it.
		if ( isset( $config['url'] ) && is_string( $config['url'] ) && '' !== $config['url'] ) {
			$parts = wp_parse_url( $config['url'] );
			if ( is_array( $parts ) ) {
				$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
				$host   = (string) ( $parts['host'] ?? ( $parts['path'] ?? '' ) );
				$port   = isset( $parts['port'] ) ? (int) $parts['port'] : null;
				$user   = isset( $parts['user'] ) ? rawurldecode( (string) $parts['user'] ) : null;
				$pass   = isset( $parts['pass'] ) ? rawurldecode( (string) $parts['pass'] ) : null;
				if ( isset( $parts['path'], $parts['host'] ) && preg_match( '#^/(\d+)$#', (string) $parts['path'], $m ) ) {
					$db = (int) $m[1];
				}
				if ( null === $pass && null !== $user ) {
					// redis://secret@host is a password with no user.
					$pass = $user;
					$user = null;
				}
			}
			$carried[] = 'url';
		}

		if ( isset( $config['scheme'] ) && is_string( $config['scheme'] ) ) {
			$scheme    = strtolower( $config['scheme'] );
			$carried[] = 'scheme';
		}
		foreach ( array( 'host', 'path', 'socket' ) as $key ) {
			if ( isset( $config[ $key ] ) && is_string( $config[ $key ] ) && '' !== $config[ $key ] ) {
				$host      = $config[ $key ];
				$carried[] = $key;
			}
		}
		if ( false !== strpos( $host, '://' ) ) {
			$scheme = strtolower( (string) strstr( $host, '://', true ) );
			$host   = substr( (string) strstr( $host, '://' ), 3 );
		}
		$scheme = str_replace( array( '://', 'rediss', 'redis' ), array( '', 'tls', 'tcp' ), $scheme );

		if ( isset( $config['port'] ) && is_numeric( $config['port'] ) ) {
			$port      = (int) $config['port'];
			$carried[] = 'port';
		}
		if ( isset( $config['database'] ) && is_numeric( $config['database'] ) ) {
			$db        = (int) $config['database'];
			$carried[] = 'database';
		}
		if ( array_key_exists( 'username', $config ) && ( is_string( $config['username'] ) || null === $config['username'] ) ) {
			$user      = (string) $config['username'];
			$carried[] = 'username';
		}
		if ( array_key_exists( 'password', $config ) && ( is_scalar( $config['password'] ) || null === $config['password'] ) ) {
			$pass      = (string) $config['password'];
			$carried[] = 'password';
		}

		/*
		 * Sentinel, replication and TLS are carried over through the
		 * topology fields, which the drop-in runs. Refusing them left the
		 * admin only one way out, deactivating the plugin by hand, and its
		 * deactivation empties the database. (#1130) A Cluster still stops
		 * the switch: the clean-up and a later restore delete the old
		 * plugin's keys with a SCAN on one server, which on a cluster misses
		 * the keys on every other primary.
		 */
		$topology = in_array( 'redis_topology', $fields, true ) && in_array( 'redis_scheme', $fields, true )
			? Redis_Topology::from_ocp_config( $config )
			: null;
		if ( ! empty( $config['cluster'] ) ) {
			$blockers[] = __( 'It connects to a Redis Cluster. xSpeed can run a Redis Cluster, but cannot yet clear the old plugin\'s keys on every node, which a switch and a later restore need. Enter the cluster in the xSpeed object cache settings yourself instead.', 'xspeed' );
		} elseif ( null !== $topology ) {
			foreach ( array( 'redis_topology', 'redis_servers', 'redis_sentinel_service', 'redis_scheme', 'redis_tls_verify', 'redis_tls_ca', 'redis_tls_cert', 'redis_tls_key' ) as $field ) {
				if ( array_key_exists( $field, $topology['settings'] ) ) {
					$settings[ $field ] = $topology['settings'][ $field ];
				}
			}
			if ( 'replication' === ( $topology['settings']['redis_topology'] ?? '' ) ) {
				// The primary is the first of `servers`, not `host`.
				$host = (string) $topology['settings']['redis_host'];
				$port = (int) $topology['settings']['redis_port'];
			}
			foreach ( array( 'sentinels', 'service', 'servers', 'tls_options' ) as $key ) {
				if ( array_key_exists( $key, $config ) ) {
					$carried[] = $key;
				}
			}
			foreach ( $topology['ignored'] as $key ) {
				$not_carried[] = $key;
			}
			if ( ! empty( $config['servers'] ) && ! isset( $topology['settings']['redis_topology'] ) && empty( $config['sentinels'] ) ) {
				$blockers[] = __( 'It lists replica servers (`servers`) xSpeed could not read.', 'xspeed' );
			}
			if ( 'tls' === $scheme ) {
				$settings['redis_scheme'] = 'tls';
			}
		} else {
			if ( ! empty( $config['servers'] ) ) {
				$blockers[] = __( 'It connects to a primary and replica servers (`servers`). xSpeed does not support replication yet.', 'xspeed' );
			}
			if ( ! empty( $config['sentinels'] ) ) {
				$blockers[] = __( 'It connects through Redis Sentinel. xSpeed does not support Sentinel yet.', 'xspeed' );
			}
			if ( 'tls' === $scheme || ! empty( $config['tls_options'] ) ) {
				$blockers[] = __( 'It connects to Redis over TLS. xSpeed does not support TLS connections yet.', 'xspeed' );
			}
		}
		if ( null !== $db && ( $db < 0 || $db > 15 ) ) {
			/* translators: %d: Redis database number. */
			$blockers[] = sprintf( __( 'It uses Redis database %d. xSpeed supports databases 0 to 15.', 'xspeed' ), $db );
		}

		if ( '' !== $host ) {
			$settings['redis_host'] = 'unix' === $scheme && '/' !== substr( $host, 0, 1 ) ? '/' . ltrim( $host, '/' ) : $host;
		}
		if ( null !== $port && $port > 0 && $port <= 65535 ) {
			$settings['redis_port'] = $port;
		}
		if ( null !== $db && $db >= 0 && $db <= 15 ) {
			$settings['redis_database'] = $db;
		}
		if ( null !== $user ) {
			$settings['redis_user'] = $user;
		}
		if ( null !== $pass ) {
			$settings['redis_password'] = $pass;
		}

		// Seconds as a float there, whole seconds here. Rounded up, never to
		// 0, which would mean "wait forever" to a socket.
		if ( isset( $config['timeout'] ) && is_numeric( $config['timeout'] ) ) {
			$settings['connection_timeout'] = (int) min( 60, max( 1, ceil( (float) $config['timeout'] ) ) );
			$carried[]                      = 'timeout';
		}
		if ( isset( $config['read_timeout'] ) && is_numeric( $config['read_timeout'] ) ) {
			if ( in_array( 'read_timeout', $fields, true ) ) {
				$settings['read_timeout'] = (int) min( 60, max( 1, ceil( (float) $config['read_timeout'] ) ) );
				$carried[]                = 'read_timeout';
			} else {
				$not_carried[] = 'read_timeout';
			}
		}
		if ( array_key_exists( 'persistent', $config ) ) {
			$settings['persistent'] = (bool) $config['persistent'];
			$carried[]              = 'persistent';
		}
		// Memory settings (#935). A serializer or lifetime xSpeed cannot
		// take as it is (msgpack, a negative number) is listed back.
		if ( isset( $config['maxttl'] ) && is_numeric( $config['maxttl'] ) && (int) $config['maxttl'] >= 0 && in_array( 'maxttl', $fields, true ) ) {
			$settings['maxttl'] = (int) min( 31536000, (int) $config['maxttl'] );
			$carried[]          = 'maxttl';
		} elseif ( array_key_exists( 'maxttl', $config ) ) {
			$not_carried[] = 'maxttl';
		}
		$serializer = isset( $config['serializer'] ) && is_string( $config['serializer'] ) ? strtolower( $config['serializer'] ) : '';
		if ( in_array( $serializer, array( 'php', 'igbinary' ), true ) && in_array( 'serializer', $fields, true ) ) {
			$settings['serializer'] = $serializer;
			$carried[]              = 'serializer';
		} elseif ( array_key_exists( 'serializer', $config ) ) {
			$not_carried[] = 'serializer';
		}

		/*
		 * The prefix seeds xSpeed's own, one level down. On a host whose Redis
		 * user may only touch keys under that prefix, keys outside it are
		 * refused, so xSpeed's must start with it too. The extra `:xspeed`
		 * keeps the two sets of keys apart, which is what lets the clean-up
		 * delete the old plugin's keys by prefix without touching ours.
		 */
		$prefix = self::normalize_prefix( $config['prefix'] ?? '' );
		if ( '' !== $prefix ) {
			$settings['key_prefix'] = $prefix . ':xspeed';
			$carried[]              = 'prefix';
		}

		foreach ( array_keys( $config ) as $key ) {
			if ( in_array( $key, self::NOT_CARRIED, true ) ) {
				$not_carried[] = (string) $key;
			}
		}

		$settings = array_intersect_key( $settings, array_flip( array_merge( array( 'backend' ), $fields ) ) );

		return array(
			'settings'    => $settings,
			'carried'     => array_values( array_unique( $carried ) ),
			'not_carried' => array_values( array_unique( $not_carried ) ),
			'blockers'    => $blockers,
			'prefix'      => $prefix,
		);
	}

	/**
	 * The prefix as it appears at the front of the other plugin's keys:
	 * letters, digits, `_` and `-` only, trimmed of `_-:$` at both ends,
	 * lower case.
	 *
	 * @param mixed $prefix Configured prefix.
	 * @return string
	 */
	public static function normalize_prefix( $prefix ): string {
		if ( ! is_scalar( $prefix ) ) {
			return '';
		}
		$prefix = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $prefix );
		return strtolower( trim( $prefix, '_-:$' ) );
	}

	/**
	 * The mapped config for this site, or null when it defines none.
	 *
	 * @return array{settings:array,carried:string[],not_carried:string[],blockers:string[],prefix:string,from:string}|null
	 */
	public static function current(): ?array {
		$read = self::read();
		if ( null === $read ) {
			return null;
		}
		$module = class_exists( __NAMESPACE__ . '\\Module_Registry' ) ? Module_Registry::get( 'object-cache' ) : null;
		// Before the module registry is up, the fields every version has.
		$fields = $module ? array_keys( $module->settings_schema() ) : array( 'redis_host', 'redis_port', 'redis_user', 'redis_password', 'redis_database', 'key_prefix', 'connection_timeout', 'persistent' );
		return self::map( $read['config'], $fields ) + array( 'from' => $read['from'] );
	}

	/**
	 * Why the config stops a switch, or '' when it does not.
	 *
	 * @return string
	 */
	public static function refusal(): string {
		$current = self::current();
		if ( null === $current || array() === $current['blockers'] ) {
			return '';
		}
		return sprintf(
			/* translators: 1: WP_REDIS_CONFIG or OBJECTCACHE_CONFIG, 2: reasons. */
			__( 'The Redis settings in %1$s cannot be used yet. %2$s Until then, keep the current object cache, or enter a single Redis server in the xSpeed object cache settings.', 'xspeed' ),
			'env' === $current['from'] ? self::ENV : self::CONSTANT,
			implode( ' ', $current['blockers'] )
		);
	}

	/**
	 * A summary for the panel: which keys were carried over and which not.
	 * Never the values, so no password or token leaves the server here.
	 *
	 * @return array{from:string,carried:string[],not_carried:string[],blockers:string[],prefix:string}|null
	 */
	public static function summary(): ?array {
		$current = self::current();
		if ( null === $current ) {
			return null;
		}
		return array(
			'from'        => 'env' === $current['from'] ? self::ENV : self::CONSTANT,
			'carried'     => $current['carried'],
			'not_carried' => $current['not_carried'],
			'blockers'    => $current['blockers'],
			'prefix'      => $current['prefix'],
		);
	}
}
