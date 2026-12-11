<?php
/**
 * Plugin Name: xSpeed Object Cache
 * Plugin URI: https://wordpress.org/plugins/xspeed/
 * Description: Persistent object cache for Redis and Memcached, installed and managed by the xSpeed plugin.
 * Version: {{XSPEED_VERSION}}
 * Author: WPDeveloper
 * License: GPLv2 or later
 *
 * XSPEED_OBJECT_CACHE_DROPIN
 *
 * xSpeed's self-contained persistent object cache drop-in.
 *
 * Supports Redis (phpredis extension, with a graceful no-op fall-through when
 * absent) and Memcached. Implements the full WordPress object-cache API as a
 * global WP_Object_Cache class + wp_cache_* functions.
 *
 * Design principles:
 *   - NEVER fatal the site. If the backend can't be reached, we degrade to a
 *     non-persistent in-request array cache. A misconfigured Redis must never
 *     take a site down — that's why connection_timeout defaults low.
 *   - Read config from constants written by xSpeed into wp-config.php
 *     (XSPEED_OC_*), falling back to the widely-used WP_REDIS_* conventions so
 *     existing setups keep working.
 *   - WP-compliant: groups, global groups, multisite blog-id prefixing,
 *     add/get/set/delete/incr/decr/replace, flush, get_multiple, add_multiple.
 *
 * This file is copied to wp-content/object-cache.php by xSpeed when the user
 * clicks "Enable Object Cache". It is loaded by WordPress very early
 * (wp-settings.php), before most of core — so it must be self-sufficient.
 *
 * @package XSpeed
 */

defined( 'ABSPATH' ) || exit;

// -----------------------------------------------------------------------------
// Config resolution. Prefer xSpeed's own XSPEED_OC_* constants; fall back to the
// de-facto WP_REDIS_* / $memcached_servers conventions so we interoperate.
// -----------------------------------------------------------------------------
if ( ! function_exists( 'xspeed_oc_config' ) ) {
	/**
	 * Resolve a single config value from constants with sane defaults.
	 */
	function xspeed_oc_config( $key, $default ) {
		// Keep this map in lockstep with the `constants` declared in
		// ObjectCacheModule::settings_schema(). The drop-in loads before
		// WordPress, so it cannot call Settings_Manager and the list genuinely
		// exists twice; ObjectCacheConstantParityTest asserts the two agree
		// field-for-field, because one rule in two files is how the last
		// ownership bug survived three review rounds. (#398)
		// The backend decides which host/port field to read, so it has to be
		// resolved the same way everything else is: constant first, then the
		// sidecar. Reading only the constant made a sidecar-configured
		// Memcached site read Redis's host and port.
		// Our own define loses to the sidecar for the reason given at the
		// constant loop below.
		$sc = xspeed_oc_sidecar();
		if ( defined( 'XSPEED_OC_BACKEND' ) && ! ( isset( $sc['backend'] ) && in_array( 'XSPEED_OC_BACKEND', xspeed_oc_our_constants(), true ) ) ) {
			$backend = (string) constant( 'XSPEED_OC_BACKEND' );
		} else {
			$backend = isset( $sc['backend'] ) ? (string) $sc['backend'] : '';
		}
		$is_memcached = ( 'memcached' === $backend );

		$map = array(
			'backend'  => array( 'XSPEED_OC_BACKEND' ),
			// WP_REDIS_* are Redis's own conventions, so they only answer when
			// Redis is the backend. Consulting them on Memcached made a
			// Memcached site connect to the Redis host and port -- the same
			// cross-backend bleed that one shared XSPEED_OC_HOST/PORT pair
			// caused in the panel. (#398)
			// XSPEED_OC_HOST/PORT trail the Memcached names for BACKWARD
			// COMPATIBILITY: installs configured before the split have the
			// generic pair in their block, and dropping it would move them to
			// 127.0.0.1 on upgrade -- breaking a working cache. New writes use
			// XSPEED_OC_MC_*, so the fallback fades out on the next save.
			'host'     => $is_memcached
				? array( 'XSPEED_OC_MC_HOST', 'XSPEED_OC_HOST' )
				: array( 'XSPEED_OC_HOST', 'WP_REDIS_PATH', 'WP_REDIS_HOST' ),
			'port'     => $is_memcached
				? array( 'XSPEED_OC_MC_PORT', 'XSPEED_OC_PORT' )
				: array( 'XSPEED_OC_PORT', 'WP_REDIS_PORT' ),
			// WP_REDIS_PASSWORD trails the user names on purpose: in its array
			// form it carries the ACL username too, so a site that defines only
			// the password pair still authenticates as the right user.
			'user'     => array( 'XSPEED_OC_USER', 'WP_REDIS_USERNAME', 'WP_REDIS_USER', 'WP_REDIS_PASSWORD' ),
			'password' => array( 'XSPEED_OC_PASSWORD', 'WP_REDIS_PASSWORD' ),
			'database' => array( 'XSPEED_OC_DATABASE', 'WP_REDIS_DATABASE' ),
			'timeout'  => array( 'XSPEED_OC_TIMEOUT', 'WP_REDIS_TIMEOUT' ),
			'read_timeout' => array( 'XSPEED_OC_READ_TIMEOUT', 'WP_REDIS_READ_TIMEOUT' ),
			'salt'     => array( 'XSPEED_OC_SALT', 'WP_REDIS_PREFIX', 'WP_CACHE_KEY_SALT' ),
			'persist'  => array( 'XSPEED_OC_PERSISTENT', 'WP_REDIS_PERSISTENT' ),
			// TLS and topology (#685, #938). The WP_REDIS_* names are Redis
			// Object Cache's; xspeed_oc_constant_value() turns each into the
			// value the panel shows, with the same Redis_Topology readers.
			'scheme'     => array( 'XSPEED_OC_SCHEME', 'WP_REDIS_SCHEME' ),
			'tls_verify' => array( 'XSPEED_OC_TLS_VERIFY', 'WP_REDIS_SSL_CONTEXT' ),
			'tls_ca'     => array( 'XSPEED_OC_TLS_CA', 'WP_REDIS_SSL_CONTEXT' ),
			'tls_cert'   => array( 'XSPEED_OC_TLS_CERT', 'WP_REDIS_SSL_CONTEXT' ),
			'tls_key'    => array( 'XSPEED_OC_TLS_KEY', 'WP_REDIS_SSL_CONTEXT' ),
			'topology'   => array( 'XSPEED_OC_TOPOLOGY', 'WP_REDIS_CLUSTER', 'WP_REDIS_SENTINEL', 'WP_REDIS_SERVERS' ),
			'servers'    => array( 'XSPEED_OC_SERVERS', 'WP_REDIS_CLUSTER', 'WP_REDIS_SERVERS' ),
			'service'    => array( 'XSPEED_OC_SENTINEL', 'WP_REDIS_SENTINEL' ),
			'client'     => array( 'XSPEED_OC_CLIENT', 'WP_REDIS_CLIENT' ),
			// Memory (#935): Redis Object Cache's names answer too.
			'maxttl'     => array( 'XSPEED_OC_MAXTTL', 'WP_REDIS_MAXTTL' ),
			'serializer' => array( 'XSPEED_OC_SERIALIZER', 'WP_REDIS_IGBINARY' ),
		);
		/*
		 * This drop-in's short keys mapped to the schema field names the
		 * sidecar stores. Redis and Memcached each name their own host/port
		 * field, so switching backend cannot make one read the other's value.
		 */
		$sidecar_map  = array(
			'backend'  => 'backend',
			'host'     => $is_memcached ? 'memcached_host' : 'redis_host',
			'port'     => $is_memcached ? 'memcached_port' : 'redis_port',
			'user'     => 'redis_user',
			'password' => 'redis_password',
			'database' => 'redis_database',
			'timeout'  => 'connection_timeout',
			'read_timeout' => 'read_timeout',
			'salt'     => 'key_prefix',
			'persist'  => 'persistent',
			'scheme'     => 'redis_scheme',
			'tls_verify' => 'redis_tls_verify',
			'tls_ca'     => 'redis_tls_ca',
			'tls_cert'   => 'redis_tls_cert',
			'tls_key'    => 'redis_tls_key',
			'topology'   => 'redis_topology',
			'servers'    => 'redis_servers',
			'service'    => 'redis_sentinel_service',
			'client'     => 'redis_client',
			'maxttl'     => 'maxttl',
			'serializer' => 'serializer',
		);

		/*
		 * $memcached_servers is Memcached's convention the way WP_REDIS_* is
		 * Redis's -- W3TC and the Memcached Object Cache drop-in both read it,
		 * and hosts write it. Settings_Manager resolves it for the panel, so
		 * without it here the panel and Test connection reported the host's
		 * server while the drop-in quietly used 127.0.0.1 and cached nothing:
		 * the two-truths split this whole change exists to close, on the one
		 * backend where the convention IS a global. Ranked below our own
		 * constants, matching the schema's constants-then-global order. (#398)
		 */
		if ( $is_memcached && ( 'host' === $key || 'port' === $key ) ) {
			$ours = 'host' === $key
				? array( 'XSPEED_OC_MC_HOST', 'XSPEED_OC_HOST' )
				: array( 'XSPEED_OC_MC_PORT', 'XSPEED_OC_PORT' );
			$pinned = false;
			foreach ( $ours as $const ) {
				if ( defined( $const ) ) {
					$pinned = true;
					break;
				}
			}
			if ( ! $pinned && isset( $GLOBALS['memcached_servers'] ) ) {
				$pair = xspeed_oc_first_memcached_server( $GLOBALS['memcached_servers'] );
				$slot = 'host' === $key ? 0 : 1;
				if ( null !== $pair && null !== $pair[ $slot ] ) {
					return $pair[ $slot ];
				}
			}
		}

		if ( isset( $map[ $key ] ) ) {
			/*
			 * A host's define outranks one we wrote, whatever order this map
			 * lists them in -- the same rule Settings_Manager applies for the
			 * panel. Ours only mirrors the option row, so preferring it meant a
			 * rotated host credential was ignored until someone saved. Two
			 * passes rather than a reorder, because the map's order is still
			 * right for every other case (ours before the convention). (#398)
			 */
			/*
			 * Only a name that is not ours to begin with can be promoted. Our
			 * OWN legacy aliases must never be: XSPEED_OC_HOST/PORT trail the
			 * Memcached names for backward compatibility and, on a site that
			 * ran Redis first, hold the REDIS host. Promoting one because it
			 * happened to sit outside the current fence pointed a Memcached
			 * site at the Redis server -- while the panel, which gates those
			 * aliases on the backend (`constants_when`), still showed the right
			 * value. That is the panel/runtime split this change exists to
			 * close, reopened from the other side.
			 *
			 * WP_CACHE_KEY_SALT is NEVER promoted (#430). It is not a host's
			 * namespace declaration the way WP_REDIS_* is -- it is WordPress's
			 * OWN cache-uniqueness salt, present on almost every install and
			 * usually a random value. On xCloud the provisioner writes the
			 * correct namespace as XSPEED_OC_SALT AND WordPress carries its
			 * own random WP_CACHE_KEY_SALT beside it; promoting the latter over
			 * ours pointed every write outside the ACL namespace (NOPERM) while
			 * released code -- which had no promotion pass -- worked. So for the
			 * salt, our own define always wins over WP_CACHE_KEY_SALT; a genuine
			 * WP_REDIS_PREFIX still ranks by position like any other convention.
			 */
			$ours   = xspeed_oc_our_constants();
			$sorted = array();
			foreach ( $map[ $key ] as $const ) {
				if ( 0 === strpos( $const, 'XSPEED_OC_' ) ) {
					continue;
				}
				if ( 'WP_CACHE_KEY_SALT' === $const ) {
					continue;
				}
				if ( defined( $const ) && ! in_array( $const, $ours, true ) ) {
					$sorted[] = $const;
				}
			}
			foreach ( $map[ $key ] as $const ) {
				if ( ! in_array( $const, $sorted, true ) ) {
					$sorted[] = $const;
				}
			}

			$sidecar = xspeed_oc_sidecar();
			$field   = isset( $sidecar_map[ $key ] ) ? $sidecar_map[ $key ] : null;
			foreach ( $sorted as $const ) {
				if ( ! defined( $const ) ) {
					continue;
				}
				/*
				 * A define in our block is the settings from the last save that
				 * could still write wp-config.php. A sidecar is only written
				 * when a save could not, and the next save that can write the
				 * block deletes it, so when both exist the sidecar is newer.
				 * Letting our old define win ran Redis on a read timeout of 1
				 * after the admin had saved 5 (QA round 4 on #993). A host's
				 * define is not ours and still outranks the sidecar.
				 */
				if ( null !== $field && array_key_exists( $field, $sidecar ) && in_array( $const, $ours, true ) ) {
					return xspeed_oc_credential_part( $key, $sidecar[ $field ] );
				}
				// WP_REDIS_PATH names a socket only when WP_REDIS_SCHEME is
				// `unix` in any case, the same gate the schema declares in
				// `constants_when`. Redis Object Cache uses strcasecmp(). (#566)
				if ( 'WP_REDIS_PATH' === $const && ! ( defined( 'WP_REDIS_SCHEME' ) && is_string( constant( 'WP_REDIS_SCHEME' ) ) && 0 === strcasecmp( constant( 'WP_REDIS_SCHEME' ), 'unix' ) ) ) {
					continue;
				}
				$value = constant( $const );
				// WP_REDIS_PASSWORD only answers for `user` in its array form,
				// which carries the ACL username. As a plain string it is just
				// a password: skip it, or we would authenticate with the
				// password as the username.
				if ( 'user' === $key && 'WP_REDIS_PASSWORD' === $const && ! is_array( $value ) ) {
					continue;
				}
				$readers = xspeed_oc_constant_readers();
				if ( isset( $readers[ $key ] ) ) {
					return xspeed_oc_constant_value( $key, $const, $value );
				}
				return xspeed_oc_credential_part( $key, $value );
			}
		}

		/*
		 * No constant answered. On a host where wp-config.php is not writable
		 * the panel stores the configuration in a sidecar beside this drop-in
		 * instead, so consult it before falling back to the built-in default --
		 * otherwise every setting the user saved there would be ignored at
		 * runtime while the panel showed it as active. (#398)
		 */
		$sidecar = xspeed_oc_sidecar();
		$field   = isset( $sidecar_map[ $key ] ) ? $sidecar_map[ $key ] : null;
		if ( null !== $field && array_key_exists( $field, $sidecar ) ) {
			return xspeed_oc_credential_part( $key, $sidecar[ $field ] );
		}

		return $default;
	}
}

if ( ! function_exists( 'xspeed_oc_first_memcached_server' ) ) {
	/**
	 * Host and port of the first server in a `$memcached_servers` global.
	 *
	 * Two shapes are in circulation and hosts write both:
	 *
	 *     array( array( 'host', 11211 ) )              // W3TC pair form
	 *     array( 'default' => array( 'host:11211' ) )  // Memcached Object Cache
	 *
	 * Supporting only the first left the second reading the whole "host:port"
	 * string as the hostname -- or missing entirely, since its bucket is keyed
	 * `default` rather than 0. Kept in one function because Settings_Manager
	 * has to answer identically or the panel and the runtime disagree, which is
	 * the bug this whole change closes. (#398)
	 *
	 * @param mixed $servers The global's value, unvalidated.
	 * @return array{0:?string,1:?int}|null Host and port, either possibly null.
	 */
	function xspeed_oc_first_memcached_server( $servers ) {
		if ( ! is_array( $servers ) || array() === $servers ) {
			return null;
		}

		// Either the 0th bucket or, for the keyed form, whichever comes first.
		$bucket = array_key_exists( 0, $servers ) ? $servers[0] : reset( $servers );

		/*
		 * A bucket is EITHER a [host, port] pair or a list of server entries.
		 * Telling them apart by shape, not by nesting depth: descending into
		 * array( 'mc.example', 11211 ) yields the host string and drops the
		 * port on the floor, which is the commonest form there is.
		 */
		$entry = $bucket;
		if ( is_array( $bucket ) && isset( $bucket[0] ) && is_array( $bucket[0] ) ) {
			$entry = $bucket[0];
		}

		// Pair form: [ host, port ].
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

		// "host:port", or a bare host. A unix socket path has no port and can
		// contain no colon we should split on, so only split the LAST one and
		// only when what follows is numeric.
		$at = strrpos( $entry, ':' );
		if ( false !== $at && ctype_digit( substr( $entry, $at + 1 ) ) ) {
			return array( substr( $entry, 0, $at ), (int) substr( $entry, $at + 1 ) );
		}
		return array( $entry, null );
	}
}

if ( ! function_exists( 'xspeed_oc_redis_socket' ) ) {
	/**
	 * The unix socket path a Redis host names, or '' for a network host.
	 *
	 * A copy of \XSpeed\Redis_Client::socket_path(), which this drop-in cannot
	 * call when phpredis is the client: the class is only loaded for the
	 * built-in one. ObjectCacheSocketTest runs both over the same inputs, so
	 * the panel's Test connection and the runtime agree on what a socket is.
	 * (#566)
	 *
	 * @param string $host Configured Redis host.
	 * @return string Socket path, or ''.
	 */
	function xspeed_oc_redis_socket( $host ) {
		$host = trim( (string) $host );
		if ( 0 === stripos( $host, 'unix:' ) ) {
			// unix:///path and unix:/path both name /path.
			$host = '/' . ltrim( substr( $host, 5 ), '/' );
		}
		return ( '' !== $host && '/' === $host[0] && '/' !== $host ) ? $host : '';
	}
}

if ( ! function_exists( 'xspeed_oc_constant_readers' ) ) {
	/**
	 * Config keys whose constants are read through a Redis_Topology method,
	 * the same method the settings schema names as the field's
	 * `constant_reader`. ObjectCacheConstantParityTest checks the two agree.
	 *
	 * @return array<string,string> Config key => Redis_Topology method.
	 */
	function xspeed_oc_constant_readers() {
		return array(
			'scheme'     => 'read_scheme',
			'tls_verify' => 'read_tls_verify',
			'tls_ca'     => 'read_tls_ca',
			'tls_cert'   => 'read_tls_cert',
			'tls_key'    => 'read_tls_key',
			'topology'   => 'read_topology',
			'servers'    => 'read_servers',
			'service'    => 'read_service',
			'client'     => 'read_client',
			'serializer' => 'read_serializer',
		);
	}
}

if ( ! function_exists( 'xspeed_oc_own_includes' ) ) {
	/**
	 * The includes/ folder of the plugin this drop-in was installed from,
	 * written in at install. The plugin folder is not always named xspeed
	 * (a renamed upload, a GitHub archive), and the fixed candidates then
	 * miss it, so the drop-in ran without its Redis client and topology
	 * reader (#1017). '' in the template itself.
	 *
	 * @return string
	 */
	function xspeed_oc_own_includes() {
		$dir = '{{XSPEED_INCLUDES_DIR}}';
		return 0 === strpos( $dir, '{{' ) ? '' : $dir;
	}
}

if ( ! function_exists( 'xspeed_oc_plugin_class' ) ) {
	/**
	 * Require one of the plugin's own class files, which the drop-in loads
	 * before the plugin's autoloader exists. Tries WP_PLUGIN_DIR, then the
	 * usual folders under wp-content, then the path beside this file, which
	 * survives a symlinked plugin folder. (FBS-82210)
	 *
	 * @param string $class    Fully-qualified class name.
	 * @param string $filename File under the plugin's includes/ folder.
	 * @return bool True once the class exists.
	 */
	function xspeed_oc_plugin_class( $class, $filename ) {
		if ( class_exists( $class ) ) {
			return true;
		}
		$candidates = array();
		if ( '' !== xspeed_oc_own_includes() ) {
			$candidates[] = xspeed_oc_own_includes() . '/' . $filename;
		}
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$candidates[] = WP_PLUGIN_DIR . '/xspeed/includes/' . $filename;
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$candidates[] = WP_CONTENT_DIR . '/plugins/xspeed/includes/' . $filename;
			$candidates[] = WP_CONTENT_DIR . '/mu-plugins/xspeed/includes/' . $filename;
		}
		$candidates[] = __DIR__ . '/plugins/xspeed/includes/' . $filename;

		foreach ( $candidates as $path ) {
			$real = @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir must not warn on every page.
			$path = false !== $real ? $real : $path;
			if ( file_exists( $path ) ) {
				require_once $path;
				if ( class_exists( $class ) ) {
					return true;
				}
			}
		}
		return class_exists( $class );
	}
}

if ( ! function_exists( 'xspeed_oc_constant_value' ) ) {
	/**
	 * The setting a TLS or topology constant stands for, through the
	 * Redis_Topology reader the settings schema uses for the same field.
	 * Only called when such a constant is defined, so a site without one
	 * never loads the class.
	 *
	 * @param string $key   Config key, see xspeed_oc_constant_readers().
	 * @param string $const Constant name.
	 * @param mixed  $value Its value.
	 * @return mixed
	 */
	function xspeed_oc_constant_value( $key, $const, $value ) {
		if ( ! xspeed_oc_plugin_class( '\\XSpeed\\Redis_Topology', 'class-redis-topology.php' ) ) {
			return is_scalar( $value ) ? $value : '';
		}
		$readers = xspeed_oc_constant_readers();
		return call_user_func( array( '\\XSpeed\\Redis_Topology', $readers[ $key ] ), $const, $value );
	}
}

if ( ! function_exists( 'xspeed_oc_our_constants' ) ) {
	/**
	 * Constant names defined inside OUR fenced block in wp-config.php.
	 *
	 * Ownership is decided by WHERE a define sits, exactly as
	 * Object_Cache::our_constants() decides it for the admin half. The drop-in
	 * needs the same answer for the same reason the panel does: a define we
	 * wrote is only a mirror of the option row, so a HOST define has to outrank
	 * it. Without this the drop-in kept connecting to our stale snapshot after
	 * a host rotated its credentials, while the panel -- which does apply the
	 * rule -- showed the new one. Panel and runtime disagreeing is the whole
	 * bug this change exists to remove. (#398)
	 *
	 * @return string[]
	 */
	function xspeed_oc_our_constants() {
		static $names = null;
		if ( null !== $names ) {
			return $names;
		}
		$names = array();

		// ABSPATH is defined by wp-load.php before the drop-in is included.
		$path = defined( 'ABSPATH' ) ? ABSPATH . 'wp-config.php' : '';
		if ( '' === $path || ! is_readable( $path ) ) {
			// One level up is the standard "wp-config outside the root" layout.
			$alt  = defined( 'ABSPATH' ) ? dirname( ABSPATH ) . '/wp-config.php' : '';
			$path = ( '' !== $alt && is_readable( $alt ) ) ? $alt : '';
		}
		if ( '' === $path ) {
			return $names;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- runs before WordPress; WP_Filesystem does not exist yet.
		$config = (string) @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable wp-config just means "we own nothing".
		if ( '' === $config ) {
			return $names;
		}
		if ( ! preg_match( '/\/\* BEGIN xSpeed Object Cache \*\/(.*?)\/\* END xSpeed Object Cache \*\//s', $config, $m ) ) {
			return $names;
		}
		if ( preg_match_all( "/define\(\s*'([A-Z0-9_]+)'/", $m[1], $found ) ) {
			$names = $found[1];
		}
		return $names;
	}
}

if ( ! function_exists( 'xspeed_oc_sidecar' ) ) {
	/**
	 * Configuration written beside this drop-in when wp-config.php is
	 * read-only. Returns an empty array when there is none.
	 *
	 * This file IS wp-content/object-cache.php, so the sidecar sits in the
	 * same directory -- no constant needed to locate it, which matters because
	 * WP_CONTENT_DIR is not guaranteed to be defined this early.
	 *
	 * @return array<string,mixed>
	 */
	function xspeed_oc_sidecar() {
		static $data = null;
		if ( null !== $data ) {
			return $data;
		}
		$data = array();
		$path = __DIR__ . '/xspeed-object-cache.php';
		if ( ! is_readable( $path ) ) {
			return $data;
		}

		/*
		 * This runs before WordPress, so a parse error here is a white screen
		 * on every request rather than a degraded cache. The writer renames
		 * into place atomically, but a file truncated by something else -- a
		 * failed deploy, a partial restore -- must not take the site down, so
		 * the include is guarded and any failure degrades to "no sidecar".
		 */
		try {
			$loaded = @include $path; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken sidecar must not white-screen the site.
			if ( is_array( $loaded ) ) {
				$data = $loaded;
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- degrade to no sidecar.
			$data = array();
		}
		return $data;
	}
}

if ( ! function_exists( 'xspeed_oc_seed' ) ) {
	/**
	 * What a derived salt is made from: the site URL, database and table
	 * prefix, or the install path when no URL is defined.
	 *
	 * Object_Cache::seed() builds the same string.
	 *
	 * @return string
	 */
	function xspeed_oc_seed() {
		global $table_prefix;

		$url = '';
		if ( defined( 'WP_HOME' ) ) {
			$url = (string) WP_HOME;
		} elseif ( defined( 'WP_SITEURL' ) ) {
			$url = (string) WP_SITEURL;
		}

		// WP_HOME / WP_SITEURL are OPTIONAL and absent from a stock
		// wp-config.php, so the URL is usually empty here — DB_NAME alone
		// would then be identical for two sites sharing one database and the
		// collision this salt exists to prevent would come straight back.
		// $table_prefix separates them: it is assigned in wp-config.php itself,
		// so it is already a global by the time the drop-in loads (well before
		// $wpdb exists). ABSPATH is added whenever no URL was available, since
		// two installs on one database necessarily live in different
		// directories.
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
			$seed = 'xspeed';
		}

		return $seed;
	}
}

if ( ! function_exists( 'xspeed_oc_salt' ) ) {
	/**
	 * Resolve the salt that namespaces this site's keys, as every drop-in
	 * up to #1181 did: the configured salt, else `xs` and 12 hex digits
	 * derived from the site. A drop-in from before the update running
	 * against the same Redis uses this value, so the long keys and their
	 * counter stay under it (see xspeed_oc_key_salt()).
	 *
	 * Normally the salt constant is written into wp-config.php on enable. When
	 * wp-config is NOT writable (some managed hosts) the drop-in still gets
	 * installed, so without a fallback every key would come out as
	 * `:{blog}:{group}:{key}` — identical on every install. Two sites sharing a
	 * Redis/Memcached server would then read each other's blog-details /
	 * blog-lookup entries and the second site would redirect to the first.
	 *
	 * Derived the same way Object_Cache::legacy_derived_salt() does, so a
	 * site keeps the same namespace whether the constant is present or not.
	 *
	 * @return string Non-empty salt.
	 */
	function xspeed_oc_salt() {
		$salt = (string) xspeed_oc_config( 'salt', '' );
		if ( '' !== $salt ) {
			return $salt;
		}
		return 'xs' . substr( md5( xspeed_oc_seed() ), 0, 12 );
	}
}

if ( ! function_exists( 'xspeed_oc_key_salt' ) ) {
	/**
	 * The salt of the short Redis keys (#1181): the derived salt in 8
	 * base-36 characters where xspeed_oc_salt() gives the derived 14, and
	 * any salt a host or admin chose exactly as it is, since an ACL host
	 * grants `~{salt}:*` and nothing else.
	 *
	 * A written XSPEED_OC_SALT counts as derived when it is the value this
	 * site derives: enable() wrote that value, so on most sites the
	 * constant holds it. The line itself stays, so a drop-in from before
	 * the update keeps naming the same long keys.
	 *
	 * 8 base-36 characters are 36^8 = 2.8e12 values (41.4 bits). Among n
	 * sites sharing one Redis the chance any two match is about
	 * n^2 / (2 * 36^8): 1.8e-9 for 100 sites, 1.8e-7 for 1,000, 1.8e-5 for
	 * 10,000. Object_Cache::short_salt() applies the same rule.
	 *
	 * @param string $salt xspeed_oc_salt().
	 * @return string
	 */
	function xspeed_oc_key_salt( $salt ) {
		$seed = xspeed_oc_seed();
		if ( 'xs' . substr( md5( $seed ), 0, 12 ) !== $salt ) {
			return $salt;
		}
		// 11 hex digits (44 bits) folded into 36^8, exact in a float.
		$n = fmod( (float) hexdec( substr( md5( $seed ), 0, 11 ) ), 2821109907456.0 );
		return str_pad( base_convert( sprintf( '%.0f', $n ), 10, 36 ), 8, '0', STR_PAD_LEFT );
	}
}

if ( ! function_exists( 'xspeed_oc_credential_part' ) ) {
	/**
	 * Unpack the array form of a Redis credential constant.
	 *
	 * Managed hosts that provision Redis ACL users (xCloud, Cloudways) ship
	 * the pair in one define:
	 *
	 *     define( 'WP_REDIS_PASSWORD', array( 'acl_user', 's3cret' ) );
	 *
	 * Casting that to string yields "Array" and a notice, so the site would
	 * authenticate with garbage. Split it here, at the single point both
	 * `user` and `password` resolve through, rather than in each caller.
	 *
	 * @param string $key   Config key being resolved.
	 * @param mixed  $value Raw constant value.
	 * @return mixed
	 */
	function xspeed_oc_credential_part( $key, $value ) {
		if ( ! is_array( $value ) || ( 'user' !== $key && 'password' !== $key ) ) {
			return $value;
		}
		// Scalars only. A nested value would stringify to "Array" and emit a
		// warning on EVERY request from the drop-in -- before headers are sent,
		// on the code path whose whole design rule is never to break the site.
		$parts = array_values( array_filter( $value, 'is_scalar' ) );
		if ( 'user' === $key ) {
			// A one-element array is a password with no ACL user.
			return count( $parts ) > 1 ? (string) $parts[0] : '';
		}
		return (string) ( count( $parts ) > 1 ? $parts[1] : ( $parts[0] ?? '' ) );
	}
}

if ( ! function_exists( 'xspeed_oc_disabled_by' ) ) {
	/**
	 * The constant that switches the persistent backend off, or ''.
	 *
	 * WP_REDIS_DISABLED is the line a site owner adds in an emergency, and the
	 * other Redis object caches stop on it. XSPEED_OC_DISABLED is ours and
	 * also covers Memcached. The drop-in stays loaded either way: removing it
	 * needs a file write, and this has to work when nothing else does.
	 *
	 * @return string
	 */
	function xspeed_oc_disabled_by() {
		foreach ( array( 'XSPEED_OC_DISABLED', 'WP_REDIS_DISABLED' ) as $const ) {
			if ( defined( $const ) && constant( $const ) ) {
				return $const;
			}
		}
		return '';
	}
}

if ( ! function_exists( 'xspeed_oc_lost_write_marker' ) ) {
	/**
	 * File that records a cache write the backend never received.
	 *
	 * A request that cannot reach the backend still writes to the database,
	 * so the backend keeps the old value. The next request that connects
	 * sees this file and moves to a new generation before it reads anything.
	 * It sits beside the drop-in and carries the salt, so two sites sharing a
	 * wp-content folder keep their own.
	 *
	 * @return string
	 */
	function xspeed_oc_lost_write_marker() {
		return __DIR__ . '/.xspeed-oc-lost-writes-' . substr( md5( xspeed_oc_salt() ), 0, 12 );
	}
}

// -----------------------------------------------------------------------------
// WordPress object-cache API surface. Thin wrappers over the global instance.
// -----------------------------------------------------------------------------
if ( ! function_exists( 'wp_cache_init' ) ) {

	function wp_cache_init() {
		// wp_using_ext_object_cache() stays on whatever happens to the
		// backend: core loads its own cache.php over these functions on any
		// later wp_start_object_cache() that finds it off. Transients reach
		// the database through the drop-in instead (db_transient_group()).
		$GLOBALS['wp_object_cache'] = new XSpeed_Object_Cache();
	}

	function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->add( $key, $data, $group, (int) $expire );
	}

	function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->add_multiple( $data, $group, (int) $expire );
	}

	function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->replace( $key, $data, $group, (int) $expire );
	}

	function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->set( $key, $data, $group, (int) $expire );
	}

	function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->set_multiple( $data, $group, (int) $expire );
	}

	function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
		return $GLOBALS['wp_object_cache']->get( $key, $group, $force, $found );
	}

	function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
		return $GLOBALS['wp_object_cache']->get_multiple( $keys, $group, $force );
	}

	function wp_cache_delete( $key, $group = '' ) {
		return $GLOBALS['wp_object_cache']->delete( $key, $group );
	}

	function wp_cache_delete_multiple( array $keys, $group = '' ) {
		return $GLOBALS['wp_object_cache']->delete_multiple( $keys, $group );
	}

	function wp_cache_incr( $key, $offset = 1, $group = '' ) {
		return $GLOBALS['wp_object_cache']->incr( $key, (int) $offset, $group );
	}

	function wp_cache_decr( $key, $offset = 1, $group = '' ) {
		return $GLOBALS['wp_object_cache']->decr( $key, (int) $offset, $group );
	}

	function wp_cache_flush() {
		return $GLOBALS['wp_object_cache']->flush();
	}

	function wp_cache_flush_runtime() {
		return $GLOBALS['wp_object_cache']->flush_runtime();
	}

	function wp_cache_flush_group( $group ) {
		return $GLOBALS['wp_object_cache']->flush_group( $group );
	}

	function wp_cache_supports( $feature ) {
		if ( 'flush_group' === $feature ) {
			return isset( $GLOBALS['wp_object_cache'] ) && $GLOBALS['wp_object_cache'] instanceof XSpeed_Object_Cache && $GLOBALS['wp_object_cache']->supports_flush_group();
		}
		return in_array( $feature, array( 'get_multiple', 'set_multiple', 'add_multiple', 'delete_multiple', 'flush_runtime' ), true );
	}

	function wp_cache_close() {
		return $GLOBALS['wp_object_cache']->close();
	}

	function wp_cache_add_global_groups( $groups ) {
		$GLOBALS['wp_object_cache']->add_global_groups( $groups );
	}

	function wp_cache_add_non_persistent_groups( $groups ) {
		$GLOBALS['wp_object_cache']->add_non_persistent_groups( $groups );
	}

	function wp_cache_switch_to_blog( $blog_id ) {
		$GLOBALS['wp_object_cache']->switch_to_blog( (int) $blog_id );
	}

	function wp_cache_reset() {
		// Deprecated in core; kept for back-compat.
		return $GLOBALS['wp_object_cache']->flush_runtime();
	}
}

// -----------------------------------------------------------------------------
// Extension seam (#980). This file loads before any plugin, so an add-on
// cannot change it with hooks. The Object Cache module lists extension files
// in xspeed-object-cache-extensions.php beside this file, and the cache loads
// each one before it connects. docs/adr/0003-object-cache-extension-seam.md
// has the contract; docs/guides/hooks-and-filters.md the reference.
// -----------------------------------------------------------------------------
if ( ! interface_exists( 'XSpeed_Object_Cache_Extension' ) ) {
	/**
	 * What an extension file returns.
	 */
	interface XSpeed_Object_Cache_Extension {
		/**
		 * Register on the seam. Called once per request, before the backend
		 * connects. Registration is only accepted during this call.
		 *
		 * @param XSpeed_Object_Cache_Seam $seam The seam.
		 * @return true|string True to load, or why this extension declines
		 *                     (for example a seam version it does not know).
		 */
		public function attach( XSpeed_Object_Cache_Seam $seam );
	}
}

if ( ! interface_exists( 'XSpeed_Object_Cache_Key_Store' ) ) {
	/**
	 * Stores one named key its own way, for example as a Redis hash.
	 * Deletes and flushes stay with the cache: a DEL removes any Redis type,
	 * and on_change() tells the store its key went.
	 *
	 * The $id read() and write() get is the store's own id for the key, in
	 * a namespace apart from the plain key's. A store must keep the key
	 * under that id (or another of its own), never under the plain id from
	 * XSpeed_Object_Cache_Seam::id(): once the extension is gone, the plain
	 * drop-in reads and adds the plain id with GET and SET NX, which cannot
	 * use or replace a value of another type.
	 */
	interface XSpeed_Object_Cache_Key_Store {
		/**
		 * @param string $id    The store's id for the key.
		 * @param bool   $found Set to whether the backend holds it.
		 * @return mixed The value.
		 */
		public function read( $id, &$found );

		/**
		 * @param string $id     The store's id for the key.
		 * @param mixed  $value  Value to store.
		 * @param int    $expire Seconds, 0 for none.
		 * @return bool True when the backend holds the value.
		 */
		public function write( $id, $value, $expire );
	}
}

if ( ! class_exists( 'XSpeed_Object_Cache_Seam' ) ) {
	/**
	 * Handed to XSpeed_Object_Cache_Extension::attach(). Every method an
	 * extension may use is here; the cache's own methods stay private.
	 * Reads and writes through the seam never throw: a backend failure
	 * comes back as a miss or false, the same as for the cache itself.
	 */
	final class XSpeed_Object_Cache_Seam {

		/**
		 * Seam version. It goes up when a method below changes meaning or
		 * goes away; new methods alone do not change it.
		 */
		const VERSION = 1;

		/** on_key() flag: the group is shared by every site of a network. */
		const GROUP_GLOBAL = 1;

		/** on_key() flag: the group lives only for the request. */
		const GROUP_NON_PERSISTENT = 2;

		/** @var \Closure Runs the cache's seam_* method of the same name. */
		private $call;

		/** @param \Closure $call Created by the cache with its own access. */
		public function __construct( \Closure $call ) {
			$this->call = $call;
		}

		/** @return int */
		public function version() {
			return self::VERSION;
		}

		/** @return string redis or memcached. */
		public function backend() {
			return ( $this->call )( 'fact', array( 'backend' ) );
		}

		/** @return string phpredis, relay, builtin, ext-memcached or builtin-memcached. */
		public function client() {
			return ( $this->call )( 'fact', array( 'client' ) );
		}

		/** @return bool True while the backend is in use for this request. */
		public function in_use() {
			return ( $this->call )( 'fact', array( 'in_use' ) );
		}

		// --- Registration: only inside attach() --------------------------

		/**
		 * Run $fn once the backend is connected and lost writes are
		 * recovered. Not called when the backend is not in use.
		 *
		 * @param callable $fn function(): void.
		 */
		public function on_start( callable $fn ) {
			( $this->call )( 'register', array( 'start', $fn ) );
		}

		/**
		 * Answer reads the request's own cache cannot, before the backend
		 * is asked. Never asked for a forced read. One extension may hold
		 * this.
		 *
		 * @param callable $fn function( string $id ): string|false|null. A
		 *                     string is the stored payload, false a key the
		 *                     backend is known not to hold, null "ask it".
		 */
		public function on_lookup( callable $fn ) {
			( $this->call )( 'register', array( 'lookup', $fn ) );
		}

		/**
		 * Hear about every write or delete of a persistent key, and about
		 * everything going at once (flush, group or site flush, runtime
		 * flush, a generation change), which passes null. A key held by
		 * own_key() is reported, with the store's id, when it is deleted,
		 * not when its store writes it. A forced read of a persistent key
		 * is reported too, before the backend is asked, so a copy taken
		 * earlier in the request is not served after it. May run while one
		 * of your own seam calls is in progress.
		 *
		 * @param callable $fn function( ?string $id ): void.
		 */
		public function on_change( callable $fn ) {
			( $this->call )( 'register', array( 'change', $fn ) );
		}

		/**
		 * Read and write one key through $store instead of GET and SET.
		 * Used only while the backend is in use. The store gets an id of
		 * its own for the key, apart from the plain one, and must keep the
		 * key there (see XSpeed_Object_Cache_Key_Store).
		 *
		 * @param string                        $group Cache group.
		 * @param string                        $key   Cache key.
		 * @param XSpeed_Object_Cache_Key_Store $store Its storage.
		 */
		public function own_key( $group, $key, XSpeed_Object_Cache_Key_Store $store ) {
			( $this->call )( 'register', array( 'key', array( (string) $group, (string) $key, $store ) ) );
		}

		/**
		 * Wrap stored values. $encode gets the cache's own payload and
		 * returns the bytes to store, or null to store it unchanged; the
		 * cache marks wrapped bytes with "\0" and $tag. $decode gets those
		 * bytes back and returns the payload, or false when it cannot.
		 * Integers are never passed, so counters keep working. A wrapped
		 * value read with no codec for its tag is a miss. One extension
		 * may hold this.
		 *
		 * @param string   $tag    One letter or digit naming the format.
		 * @param callable $encode function( string $payload ): ?string.
		 * @param callable $decode function( string $bytes ): string|false.
		 */
		public function codec( $tag, callable $encode, callable $decode ) {
			( $this->call )( 'register', array( 'codec', array( (string) $tag, $encode, $decode ) ) );
		}

		/**
		 * Hear about each Redis round trip: the commands sent (values
		 * included, so never log the arguments), its time and whether it
		 * came back. Not called for Memcached.
		 *
		 * @param callable $fn function( array $commands, float $seconds, bool $ok ): void.
		 */
		public function on_command( callable $fn ) {
			( $this->call )( 'register', array( 'command', $fn ) );
		}

		/**
		 * Longest lifetime of a write in $group: no expiry or a longer one
		 * becomes $seconds.
		 *
		 * @param string $group   Cache group.
		 * @param int    $seconds Lifetime, at least 1.
		 */
		public function group_lifetime( $group, $seconds ) {
			( $this->call )( 'register', array( 'lifetime', array( (string) $group, (int) $seconds ) ) );
		}

		/**
		 * Check each key and group before the cache acts on it, for a
		 * strict mode. $fn gets the operation (get, set, add, replace,
		 * delete, incr, decr), the group, the key and, for a write, the
		 * value's type from gettype(); '' for reads and deletes. Then the
		 * group's registration (GROUP_GLOBAL and GROUP_NON_PERSISTENT
		 * bits) and the written value itself (null for reads and deletes),
		 * which a check must never log or keep. It returns
		 * '' or null when the call is fine, or a short reason when it is
		 * not. The first reason in a request is logged once. With $refuse
		 * true the call is also refused: a read misses and a write or
		 * delete returns false without reaching the backend. The extension
		 * decides $refuse from its own setting. Runs for every call, so keep
		 * $fn cheap; nothing runs when no extension holds it.
		 *
		 * @param callable $fn     function( string $op, string $group, mixed $key, string $type, int $flags, mixed $value ): ?string.
		 * @param bool     $refuse True to refuse calls $fn gives a reason for.
		 */
		public function on_key( callable $fn, $refuse = false ) {
			( $this->call )( 'register', array( 'keycheck', array( $fn, (bool) $refuse ) ) );
		}

		/**
		 * Tune how a primary with replicas, Sentinel and Cluster are used.
		 * Every key is optional:
		 * - reads: 'random' spreads reads over the replicas, 'ordered'
		 *   reads from the first replica in `replicas` that is not skipped,
		 *   'with_primary' spreads them over the replicas and the primary,
		 *   'primary' reads from the primary only. Without it a primary
		 *   with replicas spreads, and Sentinel and Cluster read from the
		 *   primary only; with it they read from the replicas the sentinels
		 *   or the slot's owner name.
		 * - replicas: host:port strings, best first, for 'ordered'.
		 * - failover: 'local' (the default) or 'replica'. With 'replica',
		 *   a page that cannot reach the primary of a primary with replicas
		 *   or of Sentinel reads from a replica; its writes stay in the
		 *   page, as they do with the primary down, and it stops reading
		 *   the replica after its first write.
		 * - window: seconds after the first write the cache could not send
		 *   during which other pages still read the replica (5 to 600,
		 *   60). After it they run on their own cache until the primary
		 *   is back.
		 * - discovery_ttl: seconds the sentinels' or the cluster's answer is
		 *   reused (5 to 300, 30).
		 * One extension may hold this. Registered before the cache
		 * connects, so it applies to this request.
		 *
		 * @param array<string,mixed> $options See above.
		 */
		public function topology( array $options ) {
			( $this->call )( 'register', array( 'topology', $options ) );
		}

		/**
		 * Extra phpredis connection options, set right after connecting:
		 * tcp_keepalive, max_retries, backoff_algorithm, backoff_base,
		 * backoff_cap (integers). The bundled client ignores them.
		 *
		 * @param array<string,int> $options Option name => value.
		 */
		public function connection_options( array $options ) {
			( $this->call )( 'register', array( 'connection', $options ) );
		}

		// --- Backend access ----------------------------------------------

		/**
		 * Runtime id of a key: what on_lookup(), on_change() and the other
		 * methods here take.
		 *
		 * @return string
		 */
		public function id( $key, $group ) {
			return ( $this->call )( 'id', array( $key, $group ) );
		}

		/**
		 * Stored payloads of several ids in one MGET (getMulti on
		 * Memcached). Missing ids are false or absent.
		 *
		 * @param string[] $ids Runtime ids.
		 * @return array<string,string|false>
		 */
		public function fetch( array $ids ) {
			return ( $this->call )( 'fetch', array( $ids ) );
		}

		/**
		 * Store a payload as it is, for $ttl seconds (0 for none).
		 *
		 * @return bool
		 */
		public function store( $id, $payload, $ttl ) {
			return ( $this->call )( 'store', array( (string) $id, (string) $payload, (int) $ttl ) );
		}

		/**
		 * Send Redis commands in one round trip. Each is array( NAME,
		 * runtime id, ...args ) with NAME one of GET, SET, SETEX, DEL,
		 * HGETALL, HMSET, HDEL, EXPIRE. The cache turns ids into backend
		 * keys and follows the generation: a read is repeated in the new
		 * generation, a write's keys are deleted there instead. Replies:
		 * bool for SET, SETEX and HMSET, the value or false for GET, an
		 * array for HGETALL (empty when absent, false on an error reply), an
		 * int for the rest. A write Redis refuses replies false (null for
		 * SET and SETEX) and is recorded as a refused write, so the cache
		 * call that asked the store reports false whatever the store says.
		 *
		 * @param array $commands Commands.
		 * @param bool  $read     True when every command only reads.
		 * @return array|false Replies, or false when Redis is not in use or failed.
		 */
		public function redis( array $commands, $read = false ) {
			return ( $this->call )( 'redis', array( $commands, (bool) $read ) );
		}

		/**
		 * The payload the cache would store for $value, codec included.
		 *
		 * @return string
		 */
		public function encode( $value ) {
			return ( $this->call )( 'encode', array( $value ) );
		}

		/**
		 * The value of a stored payload.
		 *
		 * @param string $payload Stored payload.
		 * @param bool   $found   Set to false when it cannot be read.
		 * @return mixed
		 */
		public function decode( $payload, &$found = null ) {
			$out   = ( $this->call )( 'decode', array( $payload ) );
			$found = $out[0];
			return $out[1];
		}
	}
}

if ( ! function_exists( 'xspeed_oc_extension_list' ) ) {
	/**
	 * Extension files listed beside this drop-in, relative to the plugins
	 * folder. Empty, at the cost of one stat, when there are none.
	 *
	 * @param array|null  $expires Set to the end time of each file that has
	 *                             one, as Unix seconds keyed by file.
	 * @param string|null $path    The list file; tests pass another.
	 * @return string[]
	 */
	function xspeed_oc_extension_list( &$expires = null, $path = null ) {
		$expires = array();
		$path    = null === $path ? __DIR__ . '/xspeed-object-cache-extensions.php' : (string) $path;
		if ( ! @is_file( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir must not warn on every page.
			return array();
		}
		try {
			$data = @include $path; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken list must not white-screen the site.
		} catch ( \Throwable $e ) {
			return array();
		}
		if ( ! is_array( $data ) || ! isset( $data['files'] ) || ! is_array( $data['files'] ) ) {
			return array();
		}
		if ( isset( $data['expires'] ) && is_array( $data['expires'] ) ) {
			$expires = $data['expires'];
		}
		return array_values( $data['files'] );
	}
}

if ( ! function_exists( 'xspeed_oc_plugins_dir' ) ) {
	/**
	 * The plugins folder. WP_PLUGIN_DIR is defined after the object cache
	 * starts unless wp-config.php sets it, so fall back the way core does.
	 *
	 * @return string
	 */
	function xspeed_oc_plugins_dir() {
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			return (string) WP_PLUGIN_DIR;
		}
		return ( defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR : __DIR__ ) . '/plugins';
	}
}

if ( ! function_exists( 'xspeed_oc_include_extension' ) ) {
	/**
	 * Include an extension file in a scope of its own.
	 *
	 * @param string $path Checked absolute path.
	 * @return mixed What the file returns.
	 */
	function xspeed_oc_include_extension( $path ) {
		return include $path;
	}
}

// -----------------------------------------------------------------------------
// The cache implementation.
// -----------------------------------------------------------------------------
if ( ! class_exists( 'XSpeed_Object_Cache' ) ) {

	class XSpeed_Object_Cache {

		/** @var array In-request cache (always populated; also the fallback store). */
		private $cache = array();

		/** @var \Redis|\Memcached|null Persistent backend handle, or null when degraded. */
		private $conn = null;

		/** @var string redis|memcached */
		private $backend = 'redis';

		/** @var string Concrete client driving a Redis backend: phpredis|builtin. */
		private $client = 'phpredis';

		/** @var bool True once a persistent backend is connected. */
		private $persistent = false;

		/**
		 * @var bool True when the drop-in is active but could NOT connect a
		 * persistent backend, so it's silently serving a non-persistent
		 * in-request cache. Surfaced so the dashboard can report "degraded"
		 * instead of implying object caching is healthy. (FBS-82210)
		 */
		public $degraded = false;

		/** @var string Key salt / prefix (xspeed_oc_key_salt()). */
		private $salt = '';

		/**
		 * @var string The salt a drop-in from before #1181 uses on this site
		 * (xspeed_oc_salt()). The long keys, their counter and a flush in
		 * the long layout stay under it, so both drop-ins see each other's
		 * writes and flushes during a rolling deploy. The same as $salt
		 * unless the salt is derived, on Redis without Cluster.
		 */
		private $lsalt = '';

		/**
		 * @var string Why the backend is not in use, '' while it is: one of
		 * disabled, backoff, connect_failed, auth_failed, select_failed,
		 * timeout, connection_lost, stale_after_outage. Read by status, CLI and MCP.
		 */
		private $reason = '';

		/** @var string The constant that switched the backend off, or ''. */
		private $disabled_by = '';

		/** @var int Unix time until which the backend is skipped, 0 when it is not. */
		private $backoff_until = 0;

		/** @var bool True when this request found an expired backoff to clear on success. */
		private $backoff_pending = false;

		/** @var string Backoff identity: backend, host, port and database. */
		private $backoff_id = '';

		// --- TLS and topology (#685, #938). All of it stays at its default
		// on a single server over TCP or a socket.

		/** @var string standalone, replication, sentinel or cluster. */
		private $topo_mode = 'standalone';

		/** @var string Id of the discovered primary in the topology cache, '' when nothing was discovered. */
		private $topo_id = '';

		/** @var array<string,mixed>|null SSL context options, null without TLS. */
		private $tls = null;

		/** @var string host:port of the server this request writes to. */
		private $node = '';

		/** @var string Short detail for a TLS or topology failure, shown beside the reason. */
		private $reason_detail = '';

		/** @var string During a backoff, the reason of the failure that started it. */
		private $backoff_reason = '';

		/** @var array Connection arguments for the replicas and discovery: timeout, read timeout, persist, db, user, password. */
		private $conn_args = array();

		/** @var array<int,array{host:string,port:int,tls:bool,role:string}>|null Replicas to read from, null outside replication. */
		private $replica_nodes = null;

		/** @var object|null Connected replica. */
		private $replica = null;

		/** @var string host:port of the replica in use, ''. */
		private $replica_node = '';

		/** @var bool True once this request tried to connect a replica. */
		private $replica_tried = false;

		/** @var bool True once this request wrote, after which it reads from the primary. */
		private $wrote = false;

		/**
		 * @var array{0:string,1:array}|null topology() tuning: owner and
		 * options (reads, replicas, failover, window, discovery_ttl).
		 */
		private $topo_tuning = null;

		/** @var object|null Replica a page reads from while the primary is down. */
		private $ro = null;

		/**
		 * @var string Read-only failover this request: '' when not tried,
		 * replica while reading from one, wrote after this page wrote,
		 * window_over when the window after the first lost write passed,
		 * no_replica when none answered.
		 */
		private $failover = '';

		/**
		 * @var int Unix time after which this page stops reading the failover
		 * replica: the window's end, counted from the outage's first lost
		 * write, or from this page's start when none was lost yet (a write
		 * lost later starts a window that ends after this one).
		 */
		private $ro_deadline = 0;

		/** @var bool True once this request started the failover window, so a page writes the row once. */
		private $window_noted = false;

		/** @var string Topology cache file; set only by tests. */
		private $topology_path = '';

		/**
		 * @var string Reason Redis gave for refusing a write this request:
		 * oom, readonly, noperm or error. '' when none was refused.
		 */
		private $write_refusal = '';

		/** @var int Writes Redis refused this request. */
		private $write_refusal_count = 0;

		/** @var array<string,true> Every reason Redis gave this request, oldest first. */
		private $refusal_reasons = array();

		/** @var bool True once the shutdown report of a refused write is queued. */
		private $refusal_queued = false;

		/** Seconds of backoff after the first failure; doubles up to BACKOFF_MAX. */
		const BACKOFF_BASE = 2;

		/** Longest backoff in seconds. */
		const BACKOFF_MAX = 60;

		/** Option row holding the last refused write, read by status. */
		const REFUSAL_OPTION = 'xspeed_oc_write_refused';

		/** Option holding Memcached's generation floor (see generation_floor()). */
		const GENERATION_OPTION = 'xspeed_oc_generation';

		/**
		 * Option holding Redis's generation floor. Its own row since the
		 * short keys (#1181): the counter they number from starts again
		 * at 1, below the millisecond values the old counter reached.
		 */
		const REDIS_FLOOR_OPTION = 'xspeed_oc_gen';

		/**
		 * Suffix of the Redis generation counter, `{salt}:gen`. No value key
		 * can match it: those carry an uppercase letter after `{salt}:`.
		 */
		const REDIS_COUNTER_SUFFIX = ':gen';

		/**
		 * Suffix of the counter the long keys (`{salt}:g{n}:{blog}:`) used
		 * up to #1181. Only the upgrade and the reclaim touch it.
		 */
		const LEGACY_COUNTER_SUFFIX = ':generation';

		/**
		 * What follows a neighbouring salt in its keys, after its `:`: a
		 * value key, a counter or a stats key. A salt may contain `:` and
		 * `.` (`{salt}:g5:3`, `{salt}:B.shop`), so its keys can start with a
		 * head of this salt. NEIGHBOUR keeps them out of a match, but only
		 * where the keys matched are already dead: the long keys while the
		 * short ones are in use, and the flat 1.4.4 keys, in
		 * redis_flush_by_delete(). A flush of keys still in use (the current
		 * generation in it, flush_group(), flush_blog()) takes no lookahead:
		 * it deletes every key of this salt whatever its name, and a
		 * neighbour whose salt starts with the head only gets a miss (#1182).
		 * Same as the plugin's Object_Cache::NEIGHBOUR_TAIL.
		 */
		const NEIGHBOUR_TAIL = '(?:[A-Z]+(?:[1-9][0-9]*)?\.[^:]*:|g[0-9]+:[0-9]+:[^:]*:|stats:[^:]*\z|gen\z|generation\z)';

		/** NEIGHBOUR_TAIL as a lookahead after a head that ends in `:`. */
		const NEIGHBOUR = '(?!(?s:.*:)?' . self::NEIGHBOUR_TAIL . ')';

		/** Cron hook that deletes Redis keys from earlier generations. */
		const RECLAIM_HOOK = 'xspeed_oc_reclaim';

		/** Seconds the end of a flushing request may spend deleting the generation it retired. */
		const SHUTDOWN_RECLAIM_BUDGET = 0.25;

		/**
		 * Lifetime cap when none is set: none, as Redis Object Cache and
		 * Object Cache Pro ship. An expiry costs Redis memory on every key
		 * (about 25 bytes), which a warm site never gets back.
		 */
		const DEFAULT_MAXTTL = 0;

		/**
		 * First byte of a value written with igbinary. serialize() output
		 * starts with a letter, a stored int with a digit or `-`, a codec's
		 * wrap with "\0"; igbinary's own output starts with "\0" too, so it
		 * carries this byte instead.
		 */
		const IGBINARY_MARK = "\x01";

		/**
		 * @var int|null Namespace generation, read once per request and
		 * re-read whenever Redis reports that a flush moved it. Null until
		 * first read. On Memcached, 1 uses the original key shape.
		 */
		private $generation = null;

		/**
		 * @var bool True when Redis would not store the counter this request
		 *           seeded, so the generation is one no other request uses.
		 */
		private $generation_private = false;

		/** @var bool True once this request has queued the reclaim event. */
		private $reclaim_queued = false;

		/**
		 * @var int|null Lowest generation this site may use, mirrored in the
		 * database so an LRU eviction of the cached counter cannot rewind the
		 * namespace. Null until first read.
		 */
		private $generation_floor = null;

		/**
		 * @var bool True while the counter is known to be missing and the
		 * floor may still arrive with alloptions (see defer_generation()).
		 * Reads miss without a command until a write resolves it.
		 */
		private $generation_pending = false;

		/**
		 * @var bool True while the request numbers its keys from the
		 * counter up to #1181, `{salt}:generation`, in the long layout
		 * `{salt}:g{n}:{blog}:`. That counter exists only while a drop-in
		 * from before #1181 may still run against this Redis, as on a
		 * rolling deploy: in the same keys and counter as that drop-in,
		 * each sees the other's flush, flush_group() and flush_blog().
		 * The reclaim deletes the counter once no request writes it, and
		 * every request moves to the short keys (see generation_moved()).
		 */
		private $long_mode = false;

		/**
		 * @var int Highest short-layout generation this request used, so a
		 * counter it seeds again starts above it (generation_seed()).
		 */
		private $short_gen = 0;

		/** @var int|null Generation $bid_head was built for. */
		private $bid_gen = null;

		/** @var string `{salt}:{token}` for $bid_gen (see bid()). */
		private $bid_head = '';

		/** @var int Current blog id (multisite prefixing). */
		private $blog_prefix = 0;

		/** @var bool */
		private $multisite = false;

		/** @var array<string,bool> Groups shared across the whole network. */
		private $global_groups = array();

		/** @var array<string,bool> Groups that must never hit the persistent store. */
		private $non_persistent_groups = array();

		/** @var string Path of the lost-write marker, see xspeed_oc_lost_write_marker(). '' turns it off. */
		private $lost_marker = '';

		/** @var bool True once this request has left the lost-write marker. */
		private $lost_noted = false;

		/** @var int Cache hits this request. */
		public $cache_hits = 0;

		/** @var int Cache misses this request. */
		public $cache_misses = 0;

		/**
		 * @var array<string,true> Runtime ids whose stored value this request
		 *                         read and could not decode: a wrapped
		 *                         payload with no codec for its tag. An
		 *                         add() that finds one of them taken replaces
		 *                         it (redis_clear_unusable()).
		 */
		private $unreadable = array();

		// --- Extension seam state (#980). Null or empty means no extension
		// holds that hook, and the code paths below skip it with one check.

		/** Most extension files one request loads. */
		const EXTENSION_MAX = 8;

		/** Option row with the last extension failure, read by status. */
		const EXTENSION_FAILURE_OPTION = 'xspeed_oc_extension_failure';

		/**
		 * @var array<string,array{state:string,reason:string}> Each listed
		 * file and what became of it this request: loaded, refused, failed
		 * or skipped, with the reason.
		 */
		private $extensions = array();

		/** @var string File whose attach() is running, '' outside it. */
		private $ext_attaching = '';

		/** @var array<int,array{0:string,1:callable}> on_start() hooks. */
		private $ext_start = array();

		/** @var array{0:string,1:callable}|null on_lookup() hook. */
		private $ext_lookup = null;

		/** @var array<int,array{0:string,1:callable}>|null on_change() hooks. */
		private $ext_change = null;

		/** @var array<string,array<string,array{0:string,1:XSpeed_Object_Cache_Key_Store}>>|null own_key() stores by group and key. */
		private $ext_keys = null;

		/** @var array{0:string,1:string,2:callable,3:callable}|null codec(): owner, tag, encode, decode. */
		private $ext_codec = null;

		/** @var array<int,array{0:string,1:callable}>|null on_command() hooks. */
		private $ext_command = null;

		/** @var array<int,array{0:string,1:callable,2:bool}>|null on_key() checks: owner, check, refuse. */
		private $ext_keycheck = null;

		/** @var bool True once this request logged a key check reason. */
		private $keycheck_logged = false;

		/** @var array<string,array{0:string,1:int}> group_lifetime() caps by group. */
		private $ext_ttl = array();

		/**
		 * @var int Longest lifetime of a stored key in seconds, 0 for none.
		 *          A key set without an expiry, or with a longer one, gets
		 *          this one, so values nothing deletes leave Redis on their
		 *          own (#935).
		 */
		private $maxttl = 0;

		/** @var bool True when values are written with igbinary instead of serialize() (#935). */
		private $igbinary = false;

		/** @var array<string,array<string,int>> connection_options() by owner. */
		private $ext_conn = array();

		/** @var bool True once the shutdown report of an extension failure is queued. */
		private $ext_report_queued = false;

		/**
		 * Per-group hits and misses, time spent waiting on Redis and the
		 * number of Redis round trips, for this request only. Counted in
		 * memory; nothing is written anywhere unless a sample is recorded.
		 *
		 * @var array<string,int>
		 */
		private $group_hits = array();

		/** @var array<string,int> */
		private $group_misses = array();

		/** @var float Seconds spent in Redis round trips. */
		private $backend_time = 0.0;

		/** @var int Redis round trips. */
		private $backend_calls = 0;

		/** @var int Redis commands sent; a pipeline of five counts five. */
		private $backend_commands = 0;

		public function __construct() {
			$this->multisite   = function_exists( 'is_multisite' ) && is_multisite();
			$this->blog_prefix = $this->multisite ? (int) get_current_blog_id() : 0;
			$this->lsalt       = xspeed_oc_salt();
			$this->backend     = strtolower( (string) xspeed_oc_config( 'backend', 'redis' ) );
			// Memcached keeps the salt it always had: it cannot list keys,
			// so neither the old namespace nor its counter could be cleared.
			// Cluster keeps it too: both counters are read in one MGET, which
			// must not cross hash slots.
			$this->salt = 'redis' === $this->backend && 'cluster' !== (string) xspeed_oc_config( 'topology', 'standalone' )
				? xspeed_oc_key_salt( $this->lsalt )
				: $this->lsalt;
			$this->maxttl      = max( 0, (int) xspeed_oc_config( 'maxttl', self::DEFAULT_MAXTTL ) );
			// Only a PHP that can write igbinary looks the setting up. One
			// that cannot still reads serialize() values and takes an
			// igbinary one as a miss (decode()), which the next write replaces.
			$this->igbinary = function_exists( 'igbinary_serialize' ) && function_exists( 'igbinary_unserialize' )
				&& 'igbinary' === strtolower( (string) xspeed_oc_config( 'serializer', 'php' ) );

			// Non-persistent groups. We deliberately DO persist `options`
			// (incl. the autoloaded `alloptions` blob), `comment`, and
			// `counts` — these are the highest-volume, highest-hit groups,
			// and excluding them was why the persistent cache stored only a
			// fraction of the keys a mature object cache (e.g. Redis Object
			// Cache) does. Redis Object Cache persists all of them by
			// default; matching that is the whole point of the feature.
			//
			// The historical "can't deactivate a plugin" bug (FBS-82210) was
			// a stale `alloptions` being read back after a plugin write. That
			// is NOT solved by refusing to persist options — a correct cache
			// solves it by invalidating on write, which WordPress core already
			// does: update_option()/add_option()/delete_option() each call
			// wp_cache_delete( 'alloptions', 'options' ). Our delete()
			// propagates to the backend for every persistent group (see
			// delete()), so the stale blob is removed the moment WP writes an
			// option — deactivation stays correct WITH options persisted.
			//
			// `plugins` and `themes` remain non-persistent: they're tiny,
			// rebuilt cheaply per request, and never worth a round trip.
			$this->add_non_persistent_groups(
				array( 'plugins', 'themes' )
			);

			$this->lost_marker = xspeed_oc_lost_write_marker();
			// Cluster keeps the site in one hash slot through its salt. Set it
			// before the extensions attach: an id one builds while attaching
			// would otherwise name a key outside the slot (the options hash
			// was never stored on Cluster).
			if ( 'redis' === $this->backend && 'cluster' === (string) xspeed_oc_config( 'topology', 'standalone' )
				&& xspeed_oc_plugin_class( '\\XSpeed\\Redis_Topology', 'class-redis-topology.php' ) ) {
				$this->salt  = \XSpeed\Redis_Topology::cluster_salt( $this->salt );
				$this->lsalt = $this->salt;
			}
			// Before connect(), so connection options apply to this request.
			$extensions = xspeed_oc_extension_list( $expires );
			if ( ! empty( $extensions ) ) {
				$this->attach_extensions( $extensions, xspeed_oc_plugins_dir(), $expires );
			}
			$this->connect();
			if ( $this->persistent ) {
				$this->recover_lost_writes();
			} elseif ( null !== $this->topo_tuning ) {
				$this->failover_to_replica();
			}
			if ( $this->persistent && ! empty( $this->ext_start ) ) {
				$this->ext_run_start();
			}
		}

		// --- Connection -----------------------------------------------------

		private function connect() {
			$this->disabled_by = xspeed_oc_disabled_by();
			if ( '' !== $this->disabled_by ) {
				$this->reason   = 'disabled';
				$this->degraded = true;
				return;
			}

			$timeout = (float) xspeed_oc_config( 'timeout', 1 );
			try {
				if ( 'memcached' === $this->backend ) {
					$host = (string) xspeed_oc_config( 'host', '127.0.0.1' );
					$port = (int) xspeed_oc_config( 'port', 11211 );
					if ( $this->in_backoff( $host . ':' . $port ) ) {
						return;
					}

					if ( class_exists( 'Memcached' ) ) {
						// ext/memcached (preferred).
						$this->client = 'ext-memcached';
						$mc           = new Memcached();
						$mc->addServer( $host, $port );
						$mc->setOption( Memcached::OPT_CONNECT_TIMEOUT, (int) ( $timeout * 1000 ) );
						// Without these each command waits libmemcached's own
						// timeouts, seconds apiece, so a paused server held a
						// page for minutes. With them a command waits at most
						// the read timeout, and mc_result() then stops using
						// the server for the rest of the page.
						$read_ms = self::mc_read_ms( (float) xspeed_oc_config( 'read_timeout', 1 ) );
						$mc->setOption( Memcached::OPT_POLL_TIMEOUT, $read_ms );
						$mc->setOption( Memcached::OPT_SEND_TIMEOUT, $read_ms * 1000 );
						$mc->setOption( Memcached::OPT_RECV_TIMEOUT, $read_ms * 1000 );
						$stats = @$mc->getStats();
						if ( is_array( $stats ) && ! empty( $stats ) ) {
							$this->conn       = $mc;
							$this->persistent = true;
						}
					} elseif ( $this->load_builtin_memcached() ) {
						// xSpeed's own pure-PHP Memcached client.
						$this->client = 'builtin-memcached';
						$mc           = new \XSpeed\Memcached_Client( $host, $port, $timeout );
						if ( $mc->connect() && false !== $mc->version() ) {
							$this->conn       = $mc;
							$this->persistent = true;
						}
					}
					if ( ! $this->persistent ) {
						$this->fail( 'connect_failed' );
					}
				} else {
					$this->backend = 'redis';
					$host          = (string) xspeed_oc_config( 'host', '127.0.0.1' );
					$port          = (int) xspeed_oc_config( 'port', 6379 );
					$user          = (string) xspeed_oc_config( 'user', '' );
					$pass          = (string) xspeed_oc_config( 'password', '' );
					$db            = (int) xspeed_oc_config( 'database', 0 );
					$persist       = (bool) xspeed_oc_config( 'persist', false );
					// The switch summary counts one request's commands on this
					// connection (Object_Cache_Probe); a reused one would carry
					// earlier requests' counts. Only that request opens its own.
					if ( $persist && isset( $_GET['xspeed_oc_probe'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a fresh connection.
						$persist = false;
					}
					// Without it, a Redis that accepts the connection and then
					// stops answering holds every command for PHP's
					// default_socket_timeout, 60 seconds on most hosts.
					$read_timeout = (float) xspeed_oc_config( 'read_timeout', 1 );
					if ( $read_timeout <= 0 ) {
						$read_timeout = 1.0;
					}
					// TLS, replication, Sentinel and Cluster (#685, #938). A
					// single server over TCP or a socket loads none of it.
					$mode = (string) xspeed_oc_config( 'topology', 'standalone' );
					$tls  = 'tls' === strtolower( (string) xspeed_oc_config( 'scheme', 'tcp' ) )
						|| 1 === preg_match( '#^(tls|rediss|ssl)://#i', $host );
					if ( 'standalone' !== $mode && ! $tls ) {
						$tls = 1 === preg_match( '#(tls|rediss|ssl)://#i', (string) xspeed_oc_config( 'servers', '' ) );
					}
					if ( 'standalone' === $mode && ! $tls ) {
						if ( $this->in_backoff( $host . ':' . $port . ':' . $db ) ) {
							return;
						}
						$this->client = $this->redis_client_choice();
					} else {
						if ( ! xspeed_oc_plugin_class( '\\XSpeed\\Redis_Topology', 'class-redis-topology.php' ) ) {
							$this->fail( 'topology_unavailable' );
							return;
						}
						$this->client = $this->redis_client_choice();
						if ( $tls ) {
							$this->tls = \XSpeed\Redis_Topology::tls_context(
								(bool) xspeed_oc_config( 'tls_verify', true ),
								(string) xspeed_oc_config( 'tls_ca', '' ),
								(string) xspeed_oc_config( 'tls_cert', '' ),
								(string) xspeed_oc_config( 'tls_key', '' ),
								defined( 'WP_REDIS_SSL_CONTEXT' ) ? constant( 'WP_REDIS_SSL_CONTEXT' ) : null
							);
							$host = \XSpeed\Redis_Topology::bare_host( $host );
						}
						if ( 'cluster' === $mode ) {
							// One hash slot for the whole site: its MGETs and
							// the generation counter never cross slots.
							$this->salt  = \XSpeed\Redis_Topology::cluster_salt( $this->salt );
							$this->lsalt = $this->salt;
							$db          = 0;
						}
						$this->conn_args = array( $timeout, $read_timeout, $persist, $db, $user, $pass );
						if ( '' !== $this->client && 'standalone' !== $mode ) {
							$node = $this->resolve_topology( $mode, $host, $port );
							if ( null === $node ) {
								return;
							}
							$host = $node['host'];
							$port = $node['port'];
						}
						if ( $this->in_backoff( $host . ':' . $port . ':' . $db ) ) {
							$this->topology_forget();
							return;
						}
					}
					$this->node = $host . ':' . $port;

					if ( '' !== $this->client ) {
						$conn = $this->open_redis( $host, $port, $timeout, $read_timeout, $persist, $db, $user );
						if ( null === $conn ) {
							$this->topology_forget();
							$this->fail( $this->connect_reason( '' ) );
						} else {
							$this->conn = $conn;
							if ( ! empty( $this->ext_conn ) && 'phpredis' === $this->client ) {
								$this->apply_connection_options( $conn );
							}
							if ( $this->redis_login( $user, $pass, $db, $persist ) ) {
								$this->persistent = true;
							}
						}
					}
				}
			} catch ( \Throwable $e ) {
				// Any failure → stay in non-persistent mode. Never fatal.
				$this->topology_forget();
				$this->fail( $this->connect_reason( $e->getMessage(), $e ) );
			}

			// Connecting to an unreachable/unresolvable backend (e.g.
			// `Redis::pconnect()` → "getaddrinfo for redis failed", or
			// `stream_socket_client()` in our builtin clients) emits a PHP
			// warning. We `@`-suppress those above and degrade gracefully to a
			// non-persistent cache — but the warning still lingers in
			// `error_get_last()`. WP reads that at `admin_body_class` time and
			// tags every admin page `php-error`, which renders an empty banner
			// above the admin menu even though nothing is actually broken.
			//
			// Clear it so a degraded-but-handled backend doesn't masquerade as
			// a site error — but ONLY when the lingering error is OUR connect
			// warning. We never blindly wipe the slot: matching on the
			// originating file (this drop-in, or our bundled socket clients)
			// guarantees we can't swallow an unrelated warning that happened to
			// land in error_get_last() first. This does NOT touch the error
			// LOG — if WP_DEBUG_LOG is on, PHP already wrote the warning to
			// debug.log before this runs, and the explicit "NOT persisting"
			// diagnostic below is the signal meant for humans.
			if ( function_exists( 'error_clear_last' ) ) {
				$last = error_get_last();
				if ( is_array( $last ) && isset( $last['file'] ) ) {
					$file = $last['file'];
					if ( __FILE__ === $file
						|| false !== strpos( $file, 'class-redis-client.php' )
						|| false !== strpos( $file, 'class-memcached-client.php' )
					) {
						error_clear_last();
					}
				}
			}

			// The drop-in is installed (we're running), so if we didn't manage
			// to connect a persistent backend, object caching is effectively
			// doing nothing — writes succeed but evaporate at request end.
			// Flag it so detect()/the dashboard can report "degraded" instead
			// of a false-healthy state, and log once per request so the failure
			// is diagnosable rather than silent. (FBS-82210)
			if ( ! $this->persistent ) {
				$this->degraded = true;
				if ( '' === $this->reason ) {
					$this->reason = 'connect_failed';
				}
				$should_log     = function_exists( 'apply_filters' )
					? apply_filters( 'xspeed_object_cache_log_degraded', true )
					: true;
				// Diagnostic only, and only when debug logging is on — keeps
				// the production error log quiet (Plugin Check flags an
				// unconditional error_log()).
				if ( $should_log && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG-gated degraded-state diagnostic.
					error_log( sprintf(
						'[xSpeed] Object cache drop-in active but NOT persisting: could not connect a %s backend (client: %s, reason: %s). Serving a non-persistent in-request cache. Check the backend host/port and that the extension OR xSpeed\'s bundled client is loadable.',
						$this->backend,
						$this->client,
						$this->reason
					) );
				}
			}
		}

		// --- TLS and topology ---------------------------------------------

		/**
		 * The Redis client to use: Relay when chosen and loaded, phpredis
		 * unless the bundled client is chosen, else the bundled client. ''
		 * when none can load.
		 */
		private function redis_client_choice() {
			$want = strtolower( (string) xspeed_oc_config( 'client', 'auto' ) );
			if ( 'relay' === $want && class_exists( 'Relay\\Relay' ) ) {
				return 'relay';
			}
			if ( 'builtin' !== $want && class_exists( 'Redis' ) ) {
				return 'phpredis';
			}
			return $this->load_builtin_client() ? 'builtin' : '';
		}

		/** Whether the client is an extension with phpredis's API (phpredis or Relay). */
		private function ext_client() {
			return 'phpredis' === $this->client || 'relay' === $this->client;
		}

		/**
		 * Open one connection to a Redis server, without AUTH or SELECT.
		 * Exceptions from phpredis reach the caller.
		 *
		 * @return object|null The client, or null when it did not connect.
		 */
		private function open_redis( $host, $port, $timeout, $read_timeout, $persist, $db, $user ) {
			if ( 'builtin' === $this->client ) {
				$rc = new \XSpeed\Redis_Client( $host, $port, (float) $timeout, $persist, $read_timeout, $this->tls );
				if ( $rc->connect() ) {
					return $rc;
				}
				$this->reason_detail = method_exists( $rc, 'connect_error' ) ? $this->short_detail( $rc->connect_error() ) : '';
				return null;
			}
			// phpredis opens a unix socket only for a bare path with a port
			// below 1; with any real port it tries TCP to the path. (#566)
			$redis  = 'relay' === $this->client ? new \Relay\Relay() : new \Redis();
			$socket = xspeed_oc_redis_socket( $host );
			if ( '' !== $socket ) {
				$host = $socket;
				$port = 0;
			}
			// One pooled connection per server, database and user, so a site
			// never inherits a connection another site in the same PHP-FPM
			// pool left on its own database. TLS gets its own pool.
			$tls = null !== $this->tls && '' === $socket;
			$pid = 'xspeed:' . md5( $host . '|' . $port . '|' . $db . '|' . $user . ( $tls ? '|tls' : '' ) );
			if ( ! $tls ) {
				$ok = $persist
					? @$redis->pconnect( $host, $port, $timeout, $pid, 0, $read_timeout )
					: @$redis->connect( $host, $port, $timeout, null, 0, $read_timeout );
			} else {
				// The handshake runs inside the connect, so a certificate that
				// does not verify fails here, before AUTH sends a password.
				$ctx = array( 'stream' => $this->tls );
				$ok  = $persist
					? @$redis->pconnect( 'tls://' . $host, $port, $timeout, $pid, 0, $read_timeout, $ctx )
					: @$redis->connect( 'tls://' . $host, $port, $timeout, null, 0, $read_timeout, $ctx );
				if ( ! $ok ) {
					// phpredis gives no reason here. A port that takes a plain
					// TCP connection did answer, so the handshake is what failed.
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen, WordPress.PHP.NoSilencedErrors.Discouraged -- one probe on a failed connect, before WordPress loads.
					$probe = @fsockopen( $host, (int) $port, $errno, $errstr, min( 1.0, (float) $timeout ) );
					if ( $probe ) {
						fclose( $probe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the probe socket.
						$this->reason_detail = 'handshake';
					}
				}
			}
			return $ok ? $redis : null;
		}

		/**
		 * Reason for a failed connect: tls_failed when the TLS handshake
		 * failed, so the panel can say the certificate was the problem.
		 *
		 * @param string          $message Exception message, '' when none.
		 * @param \Throwable|null $e       The exception, when one was thrown.
		 * @return string
		 */
		private function connect_reason( $message, $e = null ) {
			if ( '' !== $message ) {
				$this->reason_detail = $this->short_detail( $message );
			}
			// phpredis reports a failed handshake only as "Redis server went
			// away"; a refused or unreachable port says so in other words.
			if ( null !== $this->tls && preg_match( '/ssl|tls|certificate|handshake|crypto|went away|unknown error/i', $this->reason_detail ) ) {
				if ( ! preg_match( '/ssl|certificate|crypto/i', $this->reason_detail ) ) {
					$this->reason_detail = 'The TLS handshake failed: the certificate is not trusted, it names another host, or the server does not use TLS on this port.';
				}
				return 'tls_failed';
			}
			return null === $e ? 'connect_failed' : $this->transport_reason( $e );
		}

		/** The useful end of an OpenSSL or client error, for the panel. No secrets reach it. */
		private function short_detail( $message ) {
			$message = (string) $message;
			$at      = stripos( $message, 'OpenSSL Error messages:' );
			if ( false !== $at ) {
				$message = substr( $message, $at + 23 );
			}
			$message = trim( (string) preg_replace( array( '/<[^>]*>/', '/\s+/' ), array( '', ' ' ), $message ) );
			return strlen( $message ) > 200 ? substr( $message, 0, 200 ) : $message;
		}

		/**
		 * The server to write to in replication, Sentinel or Cluster mode.
		 *
		 * Sentinel and Cluster ask their servers once and reuse the answer for
		 * Redis_Topology::DISCOVERY_TTL seconds. When the sentinels or the
		 * seeds do not answer, the request goes local only and the set of
		 * servers gets the same backoff a single server would.
		 *
		 * @return array{host:string,port:int}|null Null when the request is local only.
		 */
		private function resolve_topology( $mode, $host, $port ) {
			$this->topo_mode = $mode;
			if ( 'replication' === $mode ) {
				$split = \XSpeed\Redis_Topology::split_replication(
					\XSpeed\Redis_Topology::parse_servers( (string) xspeed_oc_config( 'servers', '' ), 6379 ),
					array(
						'host' => $host,
						'port' => $port,
						'tls'  => false,
						'role' => 'primary',
					)
				);
				$this->replica_nodes = empty( $split['replicas'] ) ? null : $split['replicas'];
				return $split['primary'];
			}
			if ( 'sentinel' !== $mode && 'cluster' !== $mode ) {
				$this->topo_mode = 'standalone';
				return array(
					'host' => $host,
					'port' => $port,
				);
			}
			$sentinel = 'sentinel' === $mode;
			$nodes    = \XSpeed\Redis_Topology::parse_servers( (string) xspeed_oc_config( 'servers', '' ), $sentinel ? 26379 : 6379 );
			if ( ! $sentinel && empty( $nodes ) ) {
				$nodes = \XSpeed\Redis_Topology::parse_servers( array( $host . ':' . $port ), 6379 );
			}
			if ( empty( $nodes ) ) {
				$this->reason_detail = 'No sentinels are configured.';
				$this->fail( 'sentinel_failed' );
				return null;
			}
			$service = '';
			if ( $sentinel ) {
				$service = (string) xspeed_oc_config( 'service', '' );
				$service = '' === $service ? 'mymaster' : $service;
			}
			$slot = $sentinel ? 0 : \XSpeed\Redis_Topology::slot( $this->salt );
			$list = array();
			foreach ( $nodes as $node ) {
				$list[] = $node['host'] . ':' . $node['port'];
			}
			$list          = implode( ',', $list );
			$this->topo_id = substr( md5( $mode . '|' . $service . '|' . $slot . '|' . $list ), 0, 16 );
			$cached        = $this->topology_cache_get( $this->topo_id );
			// An answer from before the tuning asked for replicas has none:
			// ask again instead of reading from the primary for 30 seconds.
			if ( null !== $cached && isset( $cached['host'], $cached['port'] ) && ( ! $this->wants_replicas() || isset( $cached['replicas'] ) ) ) {
				$this->tuned_replicas( $cached );
				return array(
					'host' => (string) $cached['host'],
					'port' => (int) $cached['port'],
				);
			}
			if ( $this->in_backoff( $mode . ':' . $list ) ) {
				return null;
			}
			foreach ( $nodes as $node ) {
				$found = $this->discover( $node, $service, $slot );
				if ( null !== $found ) {
					if ( $this->backoff_pending ) {
						$this->backoff_clear();
					}
					$this->topology_cache_set( $this->topo_id, $found, $this->tuning( 'discovery_ttl' ) );
					if ( ! empty( $found['replicas'] ) ) {
						// Kept longer than the primary, so a page can still find
						// a replica after the primary failed and was forgotten.
						$this->topology_cache_set( 'replicas|' . $this->topo_id, array( 'replicas' => $found['replicas'] ), 600 );
					}
					$this->tuned_replicas( $found );
					return array(
						'host' => $found['host'],
						'port' => $found['port'],
					);
				}
			}
			if ( '' === $this->reason_detail ) {
				$this->reason_detail = $sentinel
					? 'No sentinel named a primary for ' . $service . '.'
					: 'No cluster node named the owner of slot ' . $slot . '.';
			}
			$this->fail( $sentinel ? 'sentinel_failed' : 'cluster_failed' );
			return null;
		}

		/**
		 * Ask one sentinel for the primary of $service, or one cluster node
		 * which primary owns $slot.
		 *
		 * @return array{host:string,port:int}|null
		 */
		private function discover( array $node, $service, $slot ) {
			list( $timeout, $read_timeout, , , $user, $pass ) = $this->conn_args;
			$conn = null;
			try {
				$conn = $this->open_redis( $node['host'], $node['port'], $timeout, $read_timeout, false, 0, '' );
				if ( null === $conn ) {
					return null;
				}
				if ( '' !== $service ) {
					$found = $this->sentinel_primary( $conn, $service );
					// A sentinel with requirepass answers NOAUTH until it
					// gets a password: the Redis login, as Object Cache Pro
					// sends it, or the password alone when the sentinel has
					// no such user. A sentinel without one is asked first,
					// so it never sees an AUTH it would refuse. (#1130)
					if ( null === $found && '' !== $pass
						&& ( $this->node_login( $conn, $user, $pass, 0, false ) || ( '' !== $user && $this->node_login( $conn, '', $pass, 0, false ) ) ) ) {
						$found = $this->sentinel_primary( $conn, $service );
						if ( null !== $found ) {
							// The NOAUTH from the first ask is not why anything failed.
							$this->reason_detail = '';
						}
					}
					if ( null !== $found && $this->wants_replicas() ) {
						$found['replicas'] = \XSpeed\Redis_Topology::sentinel_replicas( $this->node_raw( $conn, array( 'SENTINEL', 'replicas', $service ) ) );
					}
					return $found;
				}
				// Cluster nodes need the password for CLUSTER SLOTS; sentinels
				// usually have none of their own.
				if ( ( '' !== $user || '' !== $pass ) && ! $this->node_login( $conn, $user, $pass, 0, false ) ) {
					return null;
				}
				$slots = $this->node_raw( $conn, array( 'CLUSTER', 'SLOTS' ) );
				$found = \XSpeed\Redis_Topology::slot_owner( $slots, (int) $slot, $node['host'] );
				if ( null !== $found && $this->wants_replicas() ) {
					$found['replicas'] = \XSpeed\Redis_Topology::slot_replicas( $slots, (int) $slot, $node['host'] );
				}
				return $found;
			} catch ( \Throwable $e ) {
				$this->reason_detail = $this->short_detail( $e->getMessage() );
				return null;
			} finally {
				if ( null !== $conn ) {
					try {
						$conn->close();
					} catch ( \Throwable $e ) {
						unset( $e );
					}
				}
			}
		}

		/** Run a command the client has no method for. */
		/**
		 * The primary a sentinel names for $service, or null; an error reply
		 * is kept as the reason, not thrown.
		 *
		 * @return array{host:string,port:int}|null
		 */
		private function sentinel_primary( $conn, $service ) {
			try {
				return \XSpeed\Redis_Topology::sentinel_reply( $this->node_raw( $conn, array( 'SENTINEL', 'get-master-addr-by-name', $service ) ) );
			} catch ( \Throwable $e ) {
				$this->reason_detail = $this->short_detail( $e->getMessage() );
				return null;
			}
		}

		private function node_raw( $conn, array $args ) {
			if ( 'builtin' === $this->client ) {
				return $conn->raw( $args );
			}
			return $conn->rawCommand( ...$args );
		}

		/**
		 * AUTH and SELECT on a connection other than the primary's. False
		 * when Redis refused either; nothing trips the breaker.
		 */
		private function node_login( $conn, $user, $pass, $db, $persist ) {
			try {
				// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- a TLS server that refuses the client certificate makes phpredis warn here; the replica is skipped, and the page must not print the warning.
				if ( '' !== $user || '' !== $pass ) {
					$ok = 'builtin' === $this->client
						? $conn->auth( $pass, $user )
						: @$conn->auth( '' !== $user ? array( 'user' => $user, 'pass' => $pass ) : $pass );
					if ( ! $ok ) {
						return false;
					}
				}
				return ! ( $persist || $db > 0 ) || (bool) @$conn->select( (int) $db );
				// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		/**
		 * The replica this request reads from, connected on the first read.
		 * Null once the request wrote: from then on it reads from the primary,
		 * so it never reads a value older than one it just wrote.
		 *
		 * @return object|null
		 */
		private function replica_conn() {
			if ( $this->wrote || null === $this->replica_nodes || null === $this->conn ) {
				return null;
			}
			if ( null !== $this->replica || $this->replica_tried ) {
				return $this->replica;
			}
			$this->replica_tried = true;
			$pick                = $this->replica_pick( $this->replica_nodes );
			if ( null === $pick ) {
				return null;
			}
			$conn = $this->replica_open( $pick );
			if ( null !== $conn ) {
				$this->replica      = $conn;
				$this->replica_node = $pick['host'] . ':' . $pick['port'];
			}
			return $conn;
		}

		/**
		 * The replica to read from, by the topology() reads setting. Null
		 * for the primary: chosen ('primary', or the primary's turn under
		 * 'with_primary'), or the chosen replica is being skipped.
		 *
		 * @param array<int,array{host:string,port:int}> $nodes Replicas.
		 * @return array{host:string,port:int}|null
		 */
		private function replica_pick( array $nodes ) {
			if ( empty( $nodes ) ) {
				return null;
			}
			$reads = (string) $this->tuning( 'reads' );
			if ( 'primary' === $reads ) {
				return null;
			}
			if ( 'ordered' === $reads ) {
				// The first one not being skipped: a replica that failed a
				// moment ago costs no wait, and the next best takes the reads.
				foreach ( $this->ordered_replicas( $nodes ) as $node ) {
					if ( null === $this->topology_cache_get( 'replica|' . $node['host'] . ':' . $node['port'] ) ) {
						return $node;
					}
				}
				return null;
			}
			$count = count( $nodes ) + ( 'with_primary' === $reads ? 1 : 0 );
			$at    = $count > 1 ? mt_rand( 0, $count - 1 ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- spreading reads, not security.
			if ( ! isset( $nodes[ $at ] ) ) {
				return null;
			}
			$pick = $nodes[ $at ];
			return null === $this->topology_cache_get( 'replica|' . $pick['host'] . ':' . $pick['port'] ) ? $pick : null;
		}

		/** $nodes in the order topology() named, the rest after them as listed. */
		private function ordered_replicas( array $nodes ) {
			$rank  = array_flip( (array) $this->tuning( 'replicas' ) );
			$at    = 0;
			$keyed = array();
			foreach ( $nodes as $node ) {
				$where   = $node['host'] . ':' . $node['port'];
				$keyed[] = array( isset( $rank[ $where ] ) ? $rank[ $where ] : 1000 + $at, $node );
				++$at;
			}
			usort(
				$keyed,
				static function ( $a, $b ) {
					return $a[0] <=> $b[0];
				}
			);
			return array_column( $keyed, 1 );
		}

		/**
		 * Connect and log in to a replica; on a cluster, also allow reads
		 * there. A replica that fails is skipped for a few seconds.
		 *
		 * @param array{host:string,port:int} $pick Replica.
		 * @return object|null
		 */
		private function replica_open( array $pick ) {
			$where = $pick['host'] . ':' . $pick['port'];
			list( $timeout, $read_timeout, $persist, $db, $user, $pass ) = $this->conn_args;
			try {
				$conn = $this->open_redis( $pick['host'], $pick['port'], $timeout, $read_timeout, $persist, $db, $user );
				if ( null !== $conn && $this->node_login( $conn, $user, $pass, $db, $persist ) ) {
					// A cluster replica answers MOVED until the connection says
					// it reads from replicas.
					if ( 'cluster' !== $this->topo_mode ) {
						return $conn;
					}
					$ok = $this->node_raw( $conn, array( 'READONLY' ) );
					if ( true === $ok || 'OK' === strtoupper( (string) $ok ) ) {
						return $conn;
					}
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			$this->replica_down( $where );
			return null;
		}

		/** Does the topology() tuning ask for replicas Sentinel or Cluster must name? */
		private function wants_replicas() {
			if ( null === $this->topo_tuning ) {
				return false;
			}
			$reads = (string) $this->tuning( 'reads' );
			return ( '' !== $reads && 'primary' !== $reads ) || 'replica' === $this->tuning( 'failover' );
		}

		/** Use the replicas Sentinel or Cluster named, when the tuning reads from them. */
		private function tuned_replicas( array $found ) {
			$reads = (string) $this->tuning( 'reads' );
			if ( '' === $reads || 'primary' === $reads || empty( $found['replicas'] ) || ! is_array( $found['replicas'] ) ) {
				return;
			}
			$this->replica_nodes = $this->replica_rows( $found['replicas'] );
		}

		/** @return array<int,array{host:string,port:int,tls:bool,role:string}> */
		private function replica_rows( array $rows ) {
			$out = array();
			foreach ( $rows as $row ) {
				if ( is_array( $row ) && isset( $row['host'], $row['port'] ) && (int) $row['port'] > 0 ) {
					$out[] = array(
						'host' => (string) $row['host'],
						'port' => (int) $row['port'],
						'tls'  => null !== $this->tls,
						'role' => 'replica',
					);
				}
			}
			return $out;
		}

		/**
		 * A topology() value, or its default.
		 *
		 * @param string $name reads, replicas, failover, window or discovery_ttl.
		 * @return mixed
		 */
		private function tuning( $name ) {
			if ( null !== $this->topo_tuning ) {
				return $this->topo_tuning[1][ $name ];
			}
			$defaults = self::topology_options( array() );
			return $defaults[ $name ];
		}

		/**
		 * Checked topology() options with defaults filled in.
		 *
		 * @param array<string,mixed> $options See XSpeed_Object_Cache_Seam::topology().
		 * @return array{reads:string,replicas:string[],failover:string,window:int,discovery_ttl:int}
		 */
		private static function topology_options( array $options ) {
			$out = array(
				'reads'         => '',
				'replicas'      => array(),
				'failover'      => 'local',
				'window'        => 60,
				'discovery_ttl' => 0,
			);
			foreach ( $options as $name => $value ) {
				switch ( $name ) {
					case 'reads':
						if ( ! in_array( $value, array( 'random', 'ordered', 'with_primary', 'primary' ), true ) ) {
							throw new \InvalidArgumentException( 'reads is random, ordered, with_primary or primary.' );
						}
						$out['reads'] = $value;
						break;
					case 'replicas':
						if ( ! is_array( $value ) ) {
							throw new \InvalidArgumentException( 'replicas is a list of host:port strings.' );
						}
						$out['replicas'] = array_values( array_filter( array_map( 'strval', $value ), 'strlen' ) );
						break;
					case 'failover':
						if ( 'local' !== $value && 'replica' !== $value ) {
							throw new \InvalidArgumentException( 'failover is local or replica.' );
						}
						$out['failover'] = $value;
						break;
					case 'window':
						$out['window'] = max( 5, min( 600, (int) $value ) );
						break;
					case 'discovery_ttl':
						$out['discovery_ttl'] = max( 5, min( 300, (int) $value ) );
						break;
					default:
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught by attach_extensions() and kept as a status reason, never printed as HTML.
						throw new \InvalidArgumentException( 'Unknown topology option: ' . self::ext_text( (string) $name ) . '.' );
				}
			}
			return $out;
		}

		// --- Read-only failover ----------------------------------------
		// With topology() failover set to replica, a page that cannot reach
		// the primary reads from a replica instead of running on its own
		// cache. Nothing is ever written to the replica: the page stays
		// non-persistent, so every write takes the path it takes with the
		// primary down (kept in the page, the lost-write marker left so the
		// primary's cache is renewed when it is back).

		/**
		 * After connect() left the page without the primary, find a replica
		 * to read from. Only for a primary that is down, timed out, in its
		 * backoff, or that no sentinel could name; never after a refused
		 * login, a TLS failure or a disabled cache.
		 *
		 * @return void
		 */
		private function failover_to_replica() {
			if ( null === $this->topo_tuning || 'replica' !== $this->tuning( 'failover' ) || $this->persistent
				|| 'redis' !== $this->backend || '' === $this->client || empty( $this->conn_args )
				|| ( 'replication' !== $this->topo_mode && 'sentinel' !== $this->topo_mode )
				|| ! in_array( $this->reason, array( 'connect_failed', 'timeout', 'connection_lost', 'backoff', 'sentinel_failed' ), true ) ) {
				return;
			}
			$nodes = $this->replica_nodes;
			if ( empty( $nodes ) && '' !== $this->topo_id ) {
				$row   = $this->topology_cache_get( 'replicas|' . $this->topo_id );
				$nodes = is_array( $row ) && isset( $row['replicas'] ) && is_array( $row['replicas'] ) ? $this->replica_rows( $row['replicas'] ) : array();
			}
			if ( empty( $nodes ) ) {
				$this->failover = 'no_replica';
				return;
			}
			// A page in the outage wrote and the replica cannot have it: it
			// may serve values older than that write for at most the window.
			$dirty = $this->topology_cache_get( $this->readonly_id() );
			if ( null !== $dirty && time() - (int) ( $dirty['since'] ?? 0 ) > (int) $this->tuning( 'window' ) ) {
				$this->failover = 'window_over';
				return;
			}
			foreach ( $this->ordered_replicas( $nodes ) as $node ) {
				if ( null !== $this->topology_cache_get( 'replica|' . $node['host'] . ':' . $node['port'] ) ) {
					continue;
				}
				// One connect per page, as for the primary: a second silent
				// server would make the page wait twice.
				$conn = $this->replica_open( $node );
				if ( null === $conn ) {
					break;
				}
				try {
					$gen = $this->counter_reading( $conn->mget( $this->counter_keys() ) );
				} catch ( \Throwable $e ) {
					$gen = null;
				}
				if ( null === $gen ) {
					// No counter on the replica: its keys could be from any
					// generation, so none of them is safe to read.
					try {
						$conn->close();
					} catch ( \Throwable $e ) {
						unset( $e );
					}
					break;
				}
				$this->set_generation( $gen[1], $gen[0] );
				$this->ro_deadline  = ( null === $dirty ? time() : (int) ( $dirty['since'] ?? 0 ) ) + (int) $this->tuning( 'window' );
				$this->ro           = $conn;
				$this->replica_node = $node['host'] . ':' . $node['port'];
				$this->failover     = 'replica';
				return;
			}
			$this->failover = 'no_replica';
		}

		/**
		 * An extension's seam read during read-only failover, on the
		 * failover replica, in the generation the replica named. False when
		 * the window is over or the replica stopped answering.
		 *
		 * @param array    $cmds GET or HGETALL commands, key not yet set.
		 * @param string[] $ids  Runtime id of each command.
		 * @return array|false
		 */
		private function readonly_seam_read( array $cmds, array $ids ) {
			if ( time() > $this->ro_deadline ) {
				$this->readonly_stop( false );
				$this->failover = 'window_over';
				return false;
			}
			$out = array();
			try {
				foreach ( $cmds as $i => $cmd ) {
					$key = $this->bid( $ids[ $i ] );
					if ( 'HGETALL' === $cmd[0] ) {
						$out[] = $this->hash_reply( $this->ext_client() ? $this->ro->hGetAll( $key ) : $this->ro->raw( array( 'HGETALL', $key ) ) );
					} else {
						$r     = $this->ro->get( $key );
						$out[] = null === $r ? false : $r;
					}
				}
			} catch ( \Throwable $e ) {
				$out = false;
			}
			if ( false === $out || ( 'builtin' === $this->client && method_exists( $this->ro, 'is_connected' ) && ! $this->ro->is_connected() ) ) {
				$this->readonly_stop( true );
				return false;
			}
			return $out;
		}

		/** Topology cache id of the time the outage's first write was lost. */
		private function readonly_id() {
			return 'readonly|' . substr( md5( $this->salt ), 0, 12 );
		}

		/**
		 * Values of $ids from the failover replica. Empty once this page
		 * wrote, or when the replica stopped answering.
		 *
		 * @param string[] $ids Runtime ids.
		 * @return array<string,string|false>
		 */
		private function readonly_read( array $ids ) {
			if ( null === $this->ro ) {
				return array();
			}
			if ( time() > $this->ro_deadline ) {
				// A long page (cron, WP-CLI) outlived the window.
				$this->readonly_stop( false );
				$this->failover = 'window_over';
				return array();
			}
			$keys = array();
			foreach ( $ids as $id ) {
				$keys[] = $this->bid( $id );
			}
			$start = null === $this->ext_command ? 0 : hrtime( true );
			try {
				$vals = $this->ro->mget( $keys );
			} catch ( \Throwable $e ) {
				$vals = false;
			}
			$ok = is_array( $vals ) && count( $vals ) === count( $keys )
				&& ( 'builtin' !== $this->client || $this->ro->is_connected() );
			if ( 0 !== $start ) {
				$this->ext_command_event( array( array_merge( array( 'MGET' ), $keys ) ), $start, $ok );
			}
			if ( ! $ok ) {
				$this->readonly_stop( true );
				return array();
			}
			return array_combine( array_values( $ids ), array_values( $vals ) );
		}

		/**
		 * Stop reading the failover replica for the rest of the page.
		 *
		 * @param bool $down True when it failed, so it is skipped for a while.
		 * @return void
		 */
		private function readonly_stop( $down ) {
			if ( null === $this->ro ) {
				return;
			}
			try {
				$this->ro->close();
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			$this->ro = null;
			if ( $down ) {
				$this->replica_down( $this->replica_node );
				$this->failover = 'no_replica';
			}
		}

		/** Whether $group may be read from the failover replica. */
		private function readonly_group( $group ) {
			return null !== $this->ro && ! isset( $this->non_persistent_groups[ $this->group( $group ) ] );
		}

		/**
		 * MGET on the replica. False when there is none or it failed, and the
		 * caller reads from the primary. A replica that failed is skipped for
		 * the rest of the request and, through the topology cache, for a few
		 * seconds after.
		 *
		 * @return array|false
		 */
		private function replica_mget( array $keys ) {
			$conn = $this->replica_conn();
			if ( null === $conn ) {
				return false;
			}
			$start = null === $this->ext_command ? 0 : hrtime( true );
			try {
				$vals = $conn->mget( $keys );
			} catch ( \Throwable $e ) {
				$vals = false;
			}
			$ok = is_array( $vals ) && count( $vals ) === count( $keys )
				&& ( 'builtin' !== $this->client || $conn->is_connected() );
			if ( 0 !== $start ) {
				$this->ext_command_event( array( array_merge( array( 'MGET' ), $keys ) ), $start, $ok );
			}
			if ( $ok ) {
				return array_values( $vals );
			}
			try {
				$conn->close();
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			$this->replica = null;
			$this->replica_down( $this->replica_node );
			return false;
		}

		/** Skip a replica for BACKOFF_BASE * 5 seconds. */
		private function replica_down( $where ) {
			$this->topology_cache_set( 'replica|' . $where, array( 'down' => 1 ), self::BACKOFF_BASE * 5 );
		}

		/** Forget the discovered primary, so the next request asks again. */
		private function topology_forget() {
			if ( '' !== $this->topo_id ) {
				$this->topology_cache_set( $this->topo_id, null );
			}
		}

		/**
		 * A reply that says the primary this request uses is not the one to
		 * use any more. The discovered primary is forgotten. On a cluster the
		 * request goes local only, without a backoff: the next request asks
		 * the cluster again. A READONLY elsewhere stays a refused write.
		 *
		 * @param string $message Redis's error reply.
		 * @return void
		 */
		private function topology_error( $message ) {
			if ( '' === $this->topo_id || ! class_exists( '\\XSpeed\\Redis_Topology', false ) || ! \XSpeed\Redis_Topology::is_topology_error( (string) $message ) ) {
				return;
			}
			$this->topology_forget();
			if ( 'cluster' === $this->topo_mode && null !== $this->conn && ! preg_match( '/\A-?READONLY/i', ltrim( (string) $message ) ) ) {
				$this->reason_detail = $this->short_detail( $message );
				$this->fail( 'topology_changed' );
			}
		}

		/** File beside this drop-in holding discovered primaries without APCu. */
		private function topology_file() {
			return '' !== $this->topology_path ? $this->topology_path : __DIR__ . '/xspeed-object-cache-topology.php';
		}

		/**
		 * A topology cache entry that has not expired, or null.
		 *
		 * @return array|null
		 */
		private function topology_cache_get( $id ) {
			if ( $this->backoff_apcu() ) {
				$row = apcu_fetch( 'xspeed_oc_topology:' . $id );
				return is_array( $row ) ? $row : null;
			}
			$rows = $this->topology_rows();
			if ( isset( $rows[ $id ] ) && is_array( $rows[ $id ] ) && (int) ( $rows[ $id ]['until'] ?? 0 ) > time() ) {
				return $rows[ $id ];
			}
			return null;
		}

		/**
		 * Store or (with null) remove a topology cache entry.
		 *
		 * @param string     $id  Entry id.
		 * @param array|null $row Entry, or null to remove it.
		 * @param int        $ttl Seconds.
		 */
		private function topology_cache_set( $id, $row, $ttl = 0 ) {
			// The class is loaded only for a topology or TLS connection, and a
			// standalone site clearing a read-only mark after an outage got
			// here without it: a fatal on the first request back. (#692)
			$ttl = $ttl > 0 ? (int) $ttl : ( class_exists( '\\XSpeed\\Redis_Topology', false ) ? \XSpeed\Redis_Topology::DISCOVERY_TTL : 30 );
			try {
				if ( $this->backoff_apcu() ) {
					if ( null === $row ) {
						apcu_delete( 'xspeed_oc_topology:' . $id );
					} else {
						apcu_store( 'xspeed_oc_topology:' . $id, $row, $ttl );
					}
					return;
				}
				$rows = $this->topology_rows();
				if ( null === $row ) {
					if ( ! isset( $rows[ $id ] ) ) {
						return;
					}
					unset( $rows[ $id ] );
				} else {
					$row['until'] = time() + $ttl;
					$rows[ $id ]  = $row;
				}
				$now = time();
				foreach ( $rows as $key => $entry ) {
					if ( ! is_array( $entry ) || (int) ( $entry['until'] ?? 0 ) <= $now ) {
						unset( $rows[ $key ] );
					}
				}
				$file = $this->topology_file();
				$tmp  = $file . '.' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.tmp';
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- runs before WordPress; WP_Filesystem does not exist yet.
				if ( false !== @file_put_contents( $tmp, '<?php exit; ?>' . self::json( $rows ) ) && ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- a read-only wp-content means asking again next time.
					@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- clean up the temp file.
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		/** @return array<string,array> Every entry of the topology file. */
		private function topology_rows() {
			$file = $this->topology_file();
			if ( ! @is_file( $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir must not warn on every page.
				return array();
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- runs before WordPress; WP_Filesystem does not exist yet.
			$raw  = (string) @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- another request may have replaced it.
			$at   = strpos( $raw, '?>' );
			$rows = false === $at ? null : json_decode( substr( $raw, $at + 2 ), true );
			return is_array( $rows ) ? $rows : array();
		}

		/**
		 * Whether a persistent backend is actually connected. False means the
		 * drop-in is degraded (non-persistent) — see $this->degraded.
		 */
		public function is_persistent() {
			return (bool) $this->persistent;
		}

		/**
		 * Why the backend is not in use, and what Redis last refused.
		 *
		 * @return array{reason:string,disabled_by:string,backoff_until:int,write_refusal:string,detail:string,topology:array{mode:string,node:string,replica:string,tls:bool}}
		 */
		public function status() {
			return array(
				'reason'        => $this->reason,
				'disabled_by'   => $this->disabled_by,
				'backoff_until' => $this->backoff_until,
				'write_refusal' => $this->write_refusal,
				'detail'        => $this->reason_detail,
				'backoff_reason' => $this->backoff_reason,
				'topology'      => array(
					'mode'     => $this->topo_mode,
					'node'     => $this->node,
					'replica'  => $this->replica_node,
					'tls'      => null !== $this->tls,
					'reads'    => (string) $this->tuning( 'reads' ),
					'replicas' => null === $this->replica_nodes ? 0 : count( $this->replica_nodes ),
					'failover' => $this->failover,
				),
			);
		}

		/**
		 * Whether flush_group() removes a group from the backend. Memcached
		 * cannot list keys, so only Redis can.
		 */
		public function supports_flush_group() {
			return 'redis' === $this->backend;
		}

		/**
		 * AUTH and SELECT on a fresh or pooled Redis connection.
		 *
		 * A pooled connection may come back from a request that selected
		 * another database or logged in as another user, so a persistent
		 * connection always gets both. No PING: the first real command
		 * proves the connection, and a dead one trips the breaker there.
		 *
		 * @return bool False when Redis refused the login or the database.
		 */
		private function redis_login( $user, $pass, $db, $persist ) {
			$error = '';
			if ( null !== $this->tls && function_exists( 'error_clear_last' ) ) {
				error_clear_last();
			}
			if ( '' !== $user || '' !== $pass ) {
				try {
					// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- phpredis warns when a TLS server closes the connection at AUTH; login_failure() reads that warning for the reason instead of printing it on the page.
					if ( $this->ext_client() ) {
						// Redis 6+ ACL: ['user'=>..,'pass'=>..] when a username
						// is configured; legacy password-only otherwise.
						$authed = '' !== $user
							? @$this->conn->auth( array( 'user' => $user, 'pass' => $pass ) )
							: @$this->conn->auth( $pass );
					} else {
						$authed = $this->conn->auth( $pass, $user );
					}
					// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged
				} catch ( \Throwable $e ) {
					$authed = false;
					$error  = $e->getMessage();
				}
				if ( ! $authed ) {
					$this->fail( $this->login_failure( 'auth_failed', $error ) );
					return false;
				}
			}
			if ( $persist || $db > 0 ) {
				try {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same as AUTH above.
					$selected = @$this->conn->select( $db );
				} catch ( \Throwable $e ) {
					$selected = false;
					$error    = $e->getMessage();
				}
				if ( ! $selected ) {
					$this->fail( $this->login_failure( 'select_failed', $error ) );
					return false;
				}
			}
			return true;
		}

		/**
		 * Reason for a failed AUTH or SELECT.
		 *
		 * Under TLS 1.3 the server checks the client certificate after the
		 * client has finished its handshake, so a certificate the server does
		 * not accept (or a missing one) fails the first command, not the
		 * connect. Without this it read as a timeout and the panel blamed the
		 * network. The server's certificate was verified before AUTH was sent.
		 *
		 * @param string $refused Reason when Redis answered and said no.
		 * @param string $error   The client's exception message, '' when none.
		 * @return string
		 */
		private function login_failure( $refused, $error = '' ) {
			if ( $this->connection_alive() ) {
				return $refused;
			}
			if ( null !== $this->tls ) {
				$message = '';
				if ( ! $this->ext_client() && method_exists( $this->conn, 'io_error' ) ) {
					$message = (string) $this->conn->io_error();
				} else {
					$last    = error_get_last();
					$message = is_array( $last ) && isset( $last['message'] ) ? (string) $last['message'] : '';
				}
				if ( preg_match( '/ssl|certificate|alert|crypto/i', $message ) ) {
					$this->reason_detail = $this->short_detail( $message );
					return 'tls_failed';
				}
				// phpredis sometimes sees only the closed socket, or retries
				// on a new connection that the server closes the same way,
				// without OpenSSL's alert. A server that stops answering ends
				// in a read error after the read timeout instead.
				if ( preg_match( '/connection lost|reset by peer|broken pipe|while reconnecting/i', $error ) ) {
					$this->reason_detail = 'Redis closed the TLS connection at login. The server may require a client certificate, or not accept this one.';
					return 'tls_failed';
				}
			}
			return 'timeout';
		}

		/** Whether the Redis connection is still open after a failed command. */
		private function connection_alive() {
			if ( null === $this->conn ) {
				return false;
			}
			try {
				if ( $this->ext_client() ) {
					return method_exists( $this->conn, 'isConnected' ) ? (bool) $this->conn->isConnected() : true;
				}
				return method_exists( $this->conn, 'is_connected' ) ? (bool) $this->conn->is_connected() : true;
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		/**
		 * Name a failure from the exception a client threw.
		 *
		 * @param \Throwable $e The exception.
		 * @return string timeout or connection_lost.
		 */
		private function transport_reason( $e ) {
			return preg_match( '/timed? ?out|read error/i', $e->getMessage() ) ? 'timeout' : 'connection_lost';
		}

		/**
		 * Stop using the backend for the rest of this request and remember
		 * the failure for the next ones.
		 *
		 * Called after a timeout or a lost connection. Nothing is retried:
		 * a write that timed out may or may not have landed, so sending it
		 * again could store a value read before another request changed it.
		 *
		 * @param string $reason Failure name, see $reason.
		 */
		private function fail( $reason ) {
			$conn             = $this->conn;
			$open             = $this->connection_alive();
			$this->conn       = null;
			$this->persistent = false;
			$this->degraded   = true;
			$this->reason     = (string) $reason;
			if ( $open && 'redis' === $this->backend ) {
				// A pooled socket that timed out is out of step with Redis;
				// closing it keeps the next request from reading this one's
				// late reply. A socket the client already dropped is left
				// alone: phpredis close() on it reconnects and replays AUTH
				// and SELECT, which waits a second read timeout on a Redis
				// that stopped answering.
				try {
					$conn->close();
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
			if ( null !== $this->replica ) {
				try {
					$this->replica->close();
				} catch ( \Throwable $e ) {
					unset( $e );
				}
				$this->replica = null;
			}
			// A cluster that moved the slot answers again at once: the next
			// request asks it where the slot went.
			if ( 'auth_failed' !== $reason && 'select_failed' !== $reason && 'topology_changed' !== $reason ) {
				$this->backoff_record( $reason );
				// The next request asks the sentinels or the cluster again
				// instead of trusting the server that just failed.
				$this->topology_forget();
			}
			// The rest of this page stores transients in the database:
			// db_transient_group() reads $persistent on every call.
		}

		/**
		 * After a Redis call threw: an error reply leaves the connection
		 * open, a timeout or a dropped socket closes it and trips the
		 * breaker.
		 *
		 * @param \Throwable $e        The exception.
		 * @param bool       $write    True when the call carried a write.
		 * @param array[]    $commands The commands the call carried.
		 * @return void
		 */
		private function redis_failed( $e, $write, array $commands = array() ) {
			if ( $this->connection_alive() ) {
				if ( $write ) {
					$this->note_refusal( $e->getMessage(), $commands );
				}
				return;
			}
			$this->fail( $this->transport_reason( $e ) );
		}

		// --- Backoff across requests ------------------------------------
		// A backend that failed is skipped for a short, growing time, so a
		// dead or hung Redis costs one timeout every few seconds instead of
		// one on every page.

		/** APCu when this PHP has it enabled, the file otherwise. */
		private function backoff_apcu() {
			return function_exists( 'apcu_fetch' ) && function_exists( 'apcu_enabled' ) && apcu_enabled();
		}

		/** @var string Backoff file; set only by tests, which must not write beside the template. */
		private $backoff_path = '';

		/** File beside this drop-in that holds the backoff without APCu. */
		private function backoff_file() {
			return '' !== $this->backoff_path ? $this->backoff_path : __DIR__ . '/xspeed-object-cache-backoff.php';
		}

		/**
		 * Read the stored backoff.
		 *
		 * @return array{id:string,until:int,failures:int,reason:string}|null
		 */
		private function backoff_read() {
			if ( $this->backoff_apcu() ) {
				$row = apcu_fetch( 'xspeed_oc_backoff:' . $this->backoff_id );
				return is_array( $row ) ? $row : null;
			}
			$file = $this->backoff_file();
			if ( ! @is_file( $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir must not warn on every page.
				return null;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- runs before WordPress; WP_Filesystem does not exist yet.
			$raw = (string) @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file removed by another request is no backoff.
			$at  = strpos( $raw, '?>' );
			$row = false === $at ? null : json_decode( substr( $raw, $at + 2 ), true );
			return is_array( $row ) && isset( $row['id'] ) && $row['id'] === $this->backoff_id ? $row : null;
		}

		/**
		 * Whether the backend is inside its backoff window. Sets the reason
		 * when it is, and notes an expired entry to clear once the backend
		 * answers again.
		 *
		 * @param string $where Host, port and database being connected to.
		 * @return bool
		 */
		private function in_backoff( $where ) {
			$this->backoff_id = substr( md5( $this->backend . '|' . $where . '|' . $this->salt ), 0, 16 );
			$row              = $this->backoff_read();
			if ( null === $row ) {
				return false;
			}
			if ( (int) $row['until'] > time() ) {
				$this->backoff_until = (int) $row['until'];
				$this->reason        = 'backoff';
				$this->degraded      = true;
				// What started the backoff, so the panel can still say the
				// certificate was the problem while pages skip Redis.
				$this->backoff_reason = isset( $row['reason'] ) ? (string) $row['reason'] : '';
				$this->reason_detail  = isset( $row['detail'] ) ? (string) $row['detail'] : '';
				return true;
			}
			$this->backoff_pending = true;
			return false;
		}

		/**
		 * Remember a failure: 2, 4, 8 … up to 60 seconds, with a quarter of
		 * jitter so a pool of PHP workers does not retry in step.
		 *
		 * @param string $reason Failure name.
		 */
		private function backoff_record( $reason ) {
			if ( '' === $this->backoff_id ) {
				return;
			}
			try {
				$prev     = $this->backoff_read();
				$failures = null === $prev ? 1 : min( 10, (int) $prev['failures'] + 1 );
				$delay    = min( self::BACKOFF_MAX, self::BACKOFF_BASE * ( 2 ** ( $failures - 1 ) ) );
				$delay    = max( 1, (int) round( $delay * ( mt_rand( 75, 125 ) / 100 ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- jitter, not security.
				$row      = array(
					'id'       => $this->backoff_id,
					'until'    => time() + $delay,
					'failures' => $failures,
					'reason'   => (string) $reason,
					'detail'   => $this->reason_detail,
				);
				$this->backoff_until   = $row['until'];
				$this->backoff_pending = false;
				if ( $this->backoff_apcu() ) {
					apcu_store( 'xspeed_oc_backoff:' . $this->backoff_id, $row, self::BACKOFF_MAX * 2 );
					return;
				}
				$this->backoff_write( '<?php exit; ?>' . self::json( $row ) );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		/** JSON for the small records this drop-in writes, before WordPress may be loaded. */
		private static function json( array $row ) {
			return function_exists( 'wp_json_encode' ) ? (string) wp_json_encode( $row ) : (string) json_encode( $row ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- runs before WordPress loads.
		}

		/** Forget the backoff once the backend answered. */
		private function backoff_clear() {
			$this->backoff_pending = false;
			if ( $this->backoff_apcu() ) {
				apcu_delete( 'xspeed_oc_backoff:' . $this->backoff_id );
				return;
			}
			@unlink( $this->backoff_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- runs before WordPress; another request may have removed it first.
		}

		/**
		 * Replace the backoff file in one step, so a request reading it never
		 * sees half a write.
		 *
		 * @param string $contents File contents.
		 */
		private function backoff_write( $contents ) {
			$file = $this->backoff_file();
			$tmp  = $file . '.' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.tmp';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- runs before WordPress; WP_Filesystem does not exist yet.
			if ( false !== @file_put_contents( $tmp, $contents ) && ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- a read-only wp-content just means no backoff file.
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- clean up the temp file.
			}
		}

		// --- Refused writes ---------------------------------------------

		/**
		 * Record that Redis answered a write with an error.
		 *
		 * A refused write leaves the old copy in Redis when the DEL that
		 * retires it is refused too: always on a read-only replica (a
		 * failover or managed-Redis maintenance), and on any refused DEL.
		 * The database has the new value, so the lost-write marker makes the
		 * next page that connects move to a new generation before it reads,
		 * as after an outage. While Redis is still read-only that move is
		 * refused as well, and the page uses its own cache. (#1079)
		 *
		 * @param string  $message  Redis's error reply.
		 * @param array[] $commands The refused commands, when known.
		 */
		private function note_refusal( $message, array $commands = array() ) {
			$message = (string) $message;
			if ( '' === $message ) {
				return;
			}
			if ( '' !== $this->topo_id ) {
				$this->topology_error( $message );
			}
			++$this->write_refusal_count;
			if ( 0 === stripos( $message, 'OOM' ) ) {
				$this->write_refusal = 'oom';
			} elseif ( 0 === stripos( $message, 'READONLY' ) ) {
				$this->write_refusal = 'readonly';
			} elseif ( 0 === stripos( $message, 'NOPERM' ) ) {
				$this->write_refusal = 'noperm';
			} else {
				$this->write_refusal = 'error';
			}
			unset( $this->refusal_reasons[ $this->write_refusal ] );
			$this->refusal_reasons[ $this->write_refusal ] = true;
			if ( 'readonly' === $this->write_refusal || $this->has_delete( $commands ) ) {
				$this->leave_lost_marker();
			}
			if ( ! $this->refusal_queued && function_exists( 'add_action' ) ) {
				$this->refusal_queued = true;
				add_action( 'shutdown', array( $this, 'report_refusal' ), 1 );
			}
		}

		/** Whether a DEL or HDEL is among $commands. */
		private function has_delete( array $commands ) {
			foreach ( $commands as $cmd ) {
				if ( is_array( $cmd ) && isset( $cmd[0] ) && ( 'DEL' === $cmd[0] || 'HDEL' === $cmd[0] || 'UNLINK' === $cmd[0] ) ) {
					return true;
				}
			}
			return false;
		}

		/** The reason Redis gave for the last refused write in this request, or ''. */
		public function write_refusal() {
			return $this->write_refusal;
		}

		/**
		 * Record a refused write for status and the error log, and free
		 * retired generations when Redis is out of memory.
		 *
		 * Each reason is logged at most once an hour. The hour is kept per
		 * reason: one shared "last logged" time let a cache that alternated
		 * between two reasons log both on every request.
		 *
		 * Written straight to the options table: the options API goes through
		 * this cache, which is what is refusing writes.
		 *
		 * @return void
		 */
		public function report_refusal() {
			if ( '' === $this->write_refusal || ! isset( $GLOBALS['wpdb'] ) ) {
				return;
			}
			$wpdb  = $GLOBALS['wpdb'];
			$table = $this->generation_table( $wpdb );
			if ( '' === $table || ! method_exists( $wpdb, 'query' ) ) {
				return;
			}
			$now = time();
			try {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the options API reads this cache; table name is derived from $wpdb.
				$raw  = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s LIMIT 1", self::REFUSAL_OPTION ) );
				$prev = is_string( $raw ) ? json_decode( $raw, true ) : null;
				$prev = is_array( $prev ) ? $prev : array();

				$logged = isset( $prev['logged_by'] ) && is_array( $prev['logged_by'] ) ? $prev['logged_by'] : array();
				if ( empty( $logged ) && ! empty( $prev['reason'] ) && ! empty( $prev['logged'] ) ) {
					// A row from before the per-reason hours.
					$logged = array( (string) $prev['reason'] => (int) $prev['logged'] );
				}
				$reasons = empty( $this->refusal_reasons ) ? array( $this->write_refusal => true ) : $this->refusal_reasons;
				$due     = array();
				foreach ( array_keys( $reasons ) as $reason ) {
					if ( (int) ( $logged[ $reason ] ?? 0 ) < $now - 3600 ) {
						$due[]             = $reason;
						$logged[ $reason ] = $now;
					}
				}
				$reclaim = isset( $reasons['oom'] ) && 'redis' === $this->backend && (int) ( $prev['reclaimed'] ?? 0 ) < $now - 60;
				// A new latest reason is saved even when nothing is logged,
				// so status names the reason Redis gives now.
				// The server is kept so status can tell a refusal from another
				// server than the one the site uses now. (#1071)
				if ( empty( $due ) && ! $reclaim && ( $prev['reason'] ?? '' ) === $this->write_refusal && ( $prev['server'] ?? '' ) === $this->node ) {
					return;
				}
				$row = array(
					'reason'    => $this->write_refusal,
					'at'        => $now,
					'server'    => $this->node,
					'logged_by' => $logged,
					'reclaimed' => $reclaim ? $now : (int) ( $prev['reclaimed'] ?? 0 ),
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the options API writes through this cache, which is refusing writes.
				$wpdb->query(
					$wpdb->prepare(
						"INSERT INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is derived from $wpdb, never user input.
						self::REFUSAL_OPTION,
						self::json( $row )
					)
				);
				foreach ( $due as $reason ) {
					if ( ! function_exists( 'apply_filters' ) || apply_filters( 'xspeed_object_cache_log_refused', true, $reason ) ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- at most once an hour per reason; a cache that silently drops writes is worse.
						error_log( sprintf( '[xSpeed] Redis refused an object cache write (%s). The value is kept for this request only. Check Redis memory, its maxmemory-policy, or the user\'s permissions.', $reason ) );
					}
				}
				if ( $reclaim && class_exists( '\\XSpeed\\Object_Cache' ) && method_exists( '\\XSpeed\\Object_Cache', 'reclaim' ) ) {
					// Retired generations are usually what filled Redis; free
					// them now instead of waiting for WP-Cron.
					\XSpeed\Object_Cache::reclaim( null, 1.0 );
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		/** Concrete client in use: phpredis|builtin|ext-memcached|builtin-memcached|''. */
		public function client_name() {
			return $this->persistent ? (string) $this->client : '';
		}

		/**
		 * Load xSpeed's own Redis_Client on demand. The drop-in runs before
		 * the plugin's autoloader, so we require the class file directly from
		 * the plugin. Returns true once \XSpeed\Redis_Client is available.
		 */
		private function load_builtin_client() {
			return $this->load_builtin( '\\XSpeed\\Redis_Client', 'class-redis-client.php' );
		}

		/**
		 * Robustly locate + require one of xSpeed's bundled, extension-free
		 * clients. This is the linchpin of the "no extension to install"
		 * promise: on a host without phpredis/ext-memcached, the drop-in MUST
		 * be able to load this file or it silently degrades to a non-persistent
		 * cache (writes return true but never reach the backend). (FBS-82210)
		 *
		 * The original implementation only tried WP_PLUGIN_DIR — which fails
		 * when the plugin dir is symlinked, when WP_PLUGIN_DIR points somewhere
		 * unexpected, or when the constant isn't defined yet at drop-in load
		 * time. We add a __DIR__-relative candidate: the drop-in lives in
		 * wp-content/, and the plugin sits at wp-content/plugins/xspeed/includes/,
		 * so we can resolve the client relative to our own location regardless
		 * of how the plugin is mounted. realpath() also resolves symlinks.
		 *
		 * @param string $class    Fully-qualified class name to check for.
		 * @param string $filename Client file under the plugin's includes/ dir.
		 * @return bool True once the class is available.
		 */
		private function load_builtin( $class, $filename ) {
			if ( class_exists( $class ) ) {
				return true;
			}

			$candidates = array();
			if ( '' !== xspeed_oc_own_includes() ) {
				$candidates[] = xspeed_oc_own_includes() . '/' . $filename;
			}
			if ( defined( 'WP_PLUGIN_DIR' ) ) {
				$candidates[] = WP_PLUGIN_DIR . '/xspeed/includes/' . $filename;
			}
			if ( defined( 'WP_CONTENT_DIR' ) ) {
				$candidates[] = WP_CONTENT_DIR . '/plugins/xspeed/includes/' . $filename;
				$candidates[] = WP_CONTENT_DIR . '/mu-plugins/xspeed/includes/' . $filename;
			}
			// __DIR__-relative: this file is wp-content/object-cache.php, so the
			// plugin is a sibling under plugins/xspeed/ — survives symlinks and
			// odd WP_PLUGIN_DIR values the candidates above don't.
			$candidates[] = __DIR__ . '/plugins/xspeed/includes/' . $filename;

			foreach ( $candidates as $path ) {
				if ( ! $path ) {
					continue;
				}
				$real = @realpath( $path );
				$path = false !== $real ? $real : $path;
				if ( file_exists( $path ) ) {
					require_once $path;
					if ( class_exists( $class ) ) {
						return true;
					}
				}
			}

			return class_exists( $class );
		}

		// --- Key helpers ----------------------------------------------------

		private function group( $group ) {
			return '' === (string) $group ? 'default' : (string) $group;
		}

		/**
		 * This request's id for a key, `{salt}:{blog}:{group}:{key}`. The
		 * runtime cache is keyed by it; the backend key adds the generation
		 * (see bid()), so a generation change seen mid-request leaves values
		 * of non-persistent groups in place.
		 */
		private function full_key( $key, $group ) {
			$group  = $this->group( $group );
			$prefix = isset( $this->global_groups[ $group ] ) ? 0 : $this->blog_prefix;
			return $this->salt . ':' . $prefix . ':' . $group . ':' . $key;
		}

		/**
		 * The backend key for a runtime id.
		 *
		 * Redis: `{salt}:{G}{blog}.{group}:{key}`. `{G}` is the generation
		 * as uppercase letters (gen_token(): A for 1, Z for 26, AA for 27),
		 * and `{blog}` the site id on a network, left out for 0 (a single
		 * site, and the network-wide groups). The `.` ends the head, so a
		 * group named in capitals (`ACF`, `WC2`) is never read as part of
		 * it, and every pattern that deletes these keys matches them
		 * whatever the group is called. A flush only has to move the
		 * counter (#801). Letters then digits split one way only, so no
		 * generation and site can name another's keys, and an uppercase
		 * letter after `{salt}:` is what keeps these apart from every key
		 * shape earlier versions wrote (`{salt}:g{n}:{blog}:`, the flat
		 * `{salt}:{blog}:`) and from the counters. Up to #1181 the
		 * generation was `:g` and a millisecond time, 15 bytes more on
		 * every key than Redis Object Cache's `{prefix}wp:`; on a single
		 * site this one is as long as that for the first 26 generations
		 * and one byte longer up to 702.
		 *
		 * Memcached: generation 1 keeps the historical shape, later ones are
		 * `{salt}.g{n}:...`.
		 *
		 * @param string $id Runtime id from full_key().
		 * @return string
		 */
		private function bid( $id ) {
			$gen = $this->generation();
			if ( 'redis' === $this->backend ) {
				if ( $this->long_mode ) {
					return $this->long_salt() . ':g' . $gen . substr( $id, strlen( $this->salt ) );
				}
				if ( $gen !== $this->bid_gen ) {
					$this->bid_gen  = $gen;
					$this->bid_head = $this->salt . ':' . self::gen_token( $gen );
				}
				// The id is `{salt}:{blog}:{group}:{key}`; the blog runs from
				// after the salt's colon to the next colon.
				$from = strlen( $this->salt ) + 1;
				$cut  = strpos( $id, ':', $from );
				if ( false === $cut ) {
					return $this->bid_head . '.' . substr( $id, $from );
				}
				$blog = substr( $id, $from, $cut - $from );
				return $this->bid_head . ( '0' === $blog ? '' : $blog ) . '.' . substr( $id, $cut + 1 );
			}
			$rest = (string) substr( $id, strlen( $this->salt ) );
			$key  = 1 === $gen ? $id : $this->salt . '.g' . $gen . $rest;
			// Memcached refuses a key over 250 bytes or with a space or a
			// control character. The extension then never cached it; the
			// bundled client hashed it its own way. Hashed here, both clients
			// use the same key.
			if ( strlen( $key ) > 250 || preg_match( '/[\x00-\x20\x7f]/', $key ) ) {
				$key = $this->salt . '.h' . $gen . ':' . md5( $key );
			}
			return $key;
		}

		/**
		 * A Redis generation as the letters its keys carry: bijective base
		 * 26, A to Z, then AA. Never empty and never a digit, so the site id
		 * that may follow it reads back unambiguously.
		 *
		 * @param int $gen Generation, 1 or more.
		 * @return string
		 */
		public static function gen_token( $gen ) {
			$gen = max( 1, (int) $gen );
			$out = '';
			while ( $gen > 0 ) {
				--$gen;
				$out = chr( 65 + $gen % 26 ) . $out;
				$gen = intdiv( $gen, 26 );
			}
			return $out;
		}

		private function is_persistent_group( $group ) {
			return $this->persistent && ! isset( $this->non_persistent_groups[ $this->group( $group ) ] );
		}

		// --- Transients while nothing persists ----------------------------

		/**
		 * The transient group a call stores in the database, or ''.
		 *
		 * While nothing persists (disabled, backoff, connect, login or a
		 * command failed), a transient kept here would last only for the
		 * page: the wp-cron lock never holds, so every page starts a cron
		 * run, and every transient-backed result is rebuilt. With no object
		 * cache core keeps them in the options table; the `transient` and
		 * `site-transient` groups do the same here.
		 *
		 * wp_using_ext_object_cache() stays on. Turning it off instead (as
		 * 1.5.0 did) made any later wp_start_object_cache() load core's
		 * cache.php, which declares wp_cache_init() again: a fatal error.
		 *
		 * On a network the options are read only once ms-settings.php has
		 * set the site and network up, so until ms_loaded the page keeps
		 * its transients, as it did before.
		 *
		 * @param string $group Cache group.
		 * @return string
		 */
		private function db_transient_group( $group ) {
			if ( $this->persistent || ( 'transient' !== $group && 'site-transient' !== $group ) ) {
				return '';
			}
			if ( ! function_exists( 'get_option' ) || ! function_exists( 'add_option' ) ) {
				return '';
			}
			if ( $this->multisite && ( ! function_exists( 'did_action' ) || ! did_action( 'ms_loaded' ) ) ) {
				return '';
			}
			return $group;
		}

		/**
		 * The option names core gives a transient: the value, then its expiry.
		 *
		 * @return array{0:string,1:string}
		 */
		private static function transient_options( $key, $site ) {
			return $site
				? array( '_site_transient_' . $key, '_site_transient_timeout_' . $key )
				: array( '_transient_' . $key, '_transient_timeout_' . $key );
		}

		/**
		 * get_transient() / get_site_transient() as core runs them with no
		 * object cache: an expired transient is deleted and reads as a miss.
		 */
		private function db_transient_get( $key, $group, $force, &$found ) {
			$site                       = 'site-transient' === $group;
			list( $option, $timeout_id ) = self::transient_options( $key, $site );
			if ( $force ) {
				// Another request may have changed it since this page read it.
				$this->drop_option_copies( array( $option, $timeout_id ), $site );
			}
			$value = null;
			if ( $site ) {
				if ( ! in_array( (string) $key, array( 'update_core', 'update_plugins', 'update_themes' ), true ) ) {
					$timeout = get_site_option( $timeout_id );
					if ( false !== $timeout && $timeout < time() ) {
						delete_site_option( $option );
						delete_site_option( $timeout_id );
						$value = false;
					}
				}
				if ( null === $value ) {
					$value = get_site_option( $option );
				}
			} else {
				// Only a transient that is not autoloaded has an expiry.
				$check = ! ( function_exists( 'wp_installing' ) && wp_installing() );
				if ( $check && function_exists( 'wp_load_alloptions' ) ) {
					$alloptions = wp_load_alloptions();
					$check      = ! isset( $alloptions[ $option ] );
				}
				if ( $check ) {
					$timeout = get_option( $timeout_id );
					if ( false !== $timeout && $timeout < time() ) {
						delete_option( $option );
						delete_option( $timeout_id );
						$value = false;
					}
				}
				if ( null === $value ) {
					$value = get_option( $option );
				}
			}
			$found = false !== $value;
			if ( $found ) {
				$this->count_hit( $group );
			} else {
				$this->count_miss( $group );
			}
			return $value;
		}

		/**
		 * set_transient() / set_site_transient() as core runs them with no
		 * object cache: one with an expiry is not autoloaded.
		 */
		private function db_transient_set( $key, $data, $group, $expire ) {
			$site                       = 'site-transient' === $group;
			list( $option, $timeout_id ) = self::transient_options( $key, $site );
			$expire                     = (int) $expire;
			// Redis may still hold the copy from before: it must not come
			// back once Redis answers again.
			$this->note_lost_write( $group );
			if ( $site ) {
				if ( false === get_site_option( $option ) ) {
					if ( $expire ) {
						add_site_option( $timeout_id, time() + $expire );
					}
					return (bool) add_site_option( $option, $data );
				}
				if ( $expire ) {
					update_site_option( $timeout_id, time() + $expire );
				}
				return update_site_option( $option, $data ) || self::option_holds( $option, $data, true );
			}
			if ( false === get_option( $option ) ) {
				$autoload = true;
				if ( $expire ) {
					$autoload = false;
					add_option( $timeout_id, time() + $expire, '', false );
				}
				return (bool) add_option( $option, $data, '', $autoload );
			}
			if ( $expire ) {
				if ( false === get_option( $timeout_id ) ) {
					// An autoloaded transient that now expires: store it again,
					// not autoloaded.
					delete_option( $option );
					add_option( $timeout_id, time() + $expire, '', false );
					return (bool) add_option( $option, $data, '', false );
				}
				update_option( $timeout_id, time() + $expire );
			}
			return update_option( $option, $data ) || self::option_holds( $option, $data, false );
		}

		/** delete_transient() / delete_site_transient() as core runs them. */
		private function db_transient_delete( $key, $group ) {
			$site                       = 'site-transient' === $group;
			list( $option, $timeout_id ) = self::transient_options( $key, $site );
			$this->note_lost_write( $group );
			$deleted = $site ? delete_site_option( $option ) : delete_option( $option );
			if ( $deleted ) {
				if ( $site ) {
					delete_site_option( $timeout_id );
				} else {
					delete_option( $timeout_id );
				}
			}
			return (bool) $deleted;
		}

		/** incr() / decr() on a transient in the database, as add_to_number() counts. */
		private function db_transient_add_to_number( $key, $by, $group ) {
			$current = $this->db_transient_get( $key, $group, false, $found );
			if ( ! $found ) {
				return false;
			}
			$new = ( is_numeric( $current ) ? $current : 0 ) + $by;
			if ( $new < 0 ) {
				$new = 0;
			}
			$site                       = 'site-transient' === $group;
			list( $option, $timeout_id ) = self::transient_options( $key, $site );
			// The expiry stays as it was.
			$this->note_lost_write( $group );
			$stored = $site ? update_site_option( $option, $new ) : update_option( $option, $new );
			return $stored || self::option_holds( $option, $new, $site ) ? $new : false;
		}

		/**
		 * Whether an option already holds a value. update_option() returns
		 * false both when the database refused the write and when nothing
		 * changed (the same value, or '5' over 5, where MySQL changes no
		 * row); the cache API reports the second as stored.
		 *
		 * @param string $option Option name.
		 * @param mixed  $data   The value written.
		 * @param bool   $site   A site option.
		 * @return bool
		 */
		private static function option_holds( $option, $data, $site ) {
			$stored = $site ? get_site_option( $option ) : get_option( $option );
			return false !== $stored && self::option_text( $stored ) === self::option_text( $data );
		}

		/** A value as the options table stores it. */
		private static function option_text( $value ) {
			if ( function_exists( 'maybe_serialize' ) ) {
				$value = maybe_serialize( $value );
			}
			return is_array( $value ) || is_object( $value ) ? serialize( $value ) : (string) $value; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- compared only, never stored.
		}

		/**
		 * Drop this page's copies of some options, so the next read goes to
		 * the database. Site options are their own group on a network.
		 *
		 * @param string[] $names Option names.
		 * @param bool     $site  Site options.
		 */
		private function drop_option_copies( array $names, $site ) {
			if ( $site && $this->multisite ) {
				$network = function_exists( 'get_current_network_id' ) ? (int) get_current_network_id() : 1;
				foreach ( $names as $name ) {
					unset( $this->cache[ $this->full_key( $network . ':' . $name, 'site-options' ) ] );
				}
				$this->drop_names_from( $this->full_key( $network . ':notoptions', 'site-options' ), $names );
				return;
			}
			foreach ( $names as $name ) {
				unset( $this->cache[ $this->full_key( $name, 'options' ) ] );
			}
			$this->drop_names_from( $this->full_key( 'notoptions', 'options' ), $names );
			$this->drop_names_from( $this->full_key( 'alloptions', 'options' ), $names );
		}

		/** Take some names out of a cached option list (alloptions, notoptions). */
		private function drop_names_from( $id, array $names ) {
			if ( isset( $this->cache[ $id ] ) && is_array( $this->cache[ $id ] ) ) {
				$this->cache[ $id ] = array_diff_key( $this->cache[ $id ], array_flip( $names ) );
			}
		}

		// --- Core ops -------------------------------------------------------

		public function add( $key, $data, $group = 'default', $expire = 0 ) {
			$db = $this->db_transient_group( $this->group( $group ) );
			if ( '' !== $db ) {
				if ( wp_suspend_cache_addition() ) {
					return false;
				}
				$this->db_transient_get( $key, $db, false, $found );
				return $found ? false : $this->db_transient_set( $key, $data, $db, $expire );
			}
			if ( $this->generation_pending ) {
				$this->take_floor( $key, $data, $group );
			}
			if ( wp_suspend_cache_addition() ) {
				return false;
			}
			if ( null !== $this->ext_keycheck && $this->ext_key_refused( 'add', $key, $group, gettype( $data ), $data ) ) {
				return false;
			}
			$id = $this->full_key( $key, $group );
			// Present in THIS request's runtime cache → already added.
			if ( $this->in_runtime( $id ) ) {
				return false;
			}

			// For persistent groups, add() must fail if the key exists in the
			// BACKEND too — not just this request's runtime array. Use the
			// backend's atomic add (Redis SET NX / memcached add) so two
			// processes racing to add the same key behave correctly and the
			// existing value is never clobbered. Falling back to the runtime
			// check alone (the old behaviour) let process B overwrite a key
			// process A had already stored. (FBS-82111 Bug 2)
			if ( $this->is_persistent_group( $group ) && $this->conn ) {
				$own = null === $this->ext_keys ? null : $this->ext_key( $key, $group );
				if ( null !== $this->ext_change && null === $own ) {
					$this->ext_changed( $id );
				}
				if ( null !== $own ) {
					// No SET NX for a store of its own: what it already holds wins.
					$this->ext_key_read( $own, $id, $hit );
					if ( true === $hit ) {
						return false;
					}
					if ( null !== $hit ) {
						return $this->set( $key, $data, $group, $expire );
					}
				}
				try {
					if ( is_object( $data ) ) {
						$data = clone $data;
					}
					$expire         = $this->lifetime( $group, $expire );
					$payload        = $this->encode( $data );
					$refused_before = $this->write_refusal_count;
					$stored         = $this->backend_add( $id, $payload, (int) $expire );
					if ( ! $stored && null === $this->conn ) {
						// The breaker tripped: carry on with the runtime cache.
						return $this->set( $key, $data, $group, $expire );
					}
					if ( ! $stored && $this->memcached_refused_add() ) {
						// Memcached refused the value itself (over its item
						// size limit), so the key is not there. Keep the value
						// for this request: without it each get_post() of a
						// large post read the database and offered the post
						// again, 65 times on one page view.
						$this->degraded     = true;
						$this->cache[ $id ] = $data;
						return true;
					}
					if ( ! $stored ) {
						if ( $refused_before !== $this->write_refusal_count ) {
							// Refused, not taken: the value stays for this
							// request, as set() keeps it. (#977)
							$this->cache[ $id ] = $data;
						}
						return false; // key already exists in the backend.
					}
					$this->cache[ $id ] = $data;
					return true;
				} catch ( \Throwable $e ) {
					// Backend hiccup — fall through to the runtime-only path so
					// add() still works against the in-request array cache.
				}
			}

			return $this->set( $key, $data, $group, $expire );
		}

		public function replace( $key, $data, $group = 'default', $expire = 0 ) {
			$db = $this->db_transient_group( $this->group( $group ) );
			if ( '' !== $db ) {
				$this->db_transient_get( $key, $db, false, $found );
				return $found ? $this->db_transient_set( $key, $data, $db, $expire ) : false;
			}
			if ( null !== $this->ext_keycheck && $this->ext_key_refused( 'replace', $key, $group, gettype( $data ), $data ) ) {
				return false;
			}
			$id = $this->full_key( $key, $group );
			if ( ! $this->in_runtime( $id ) ) {
				// Whether the key exists decides the answer, so the deferred
				// misses must not stand in for the live generation.
				$this->settle_generation();
				// A stored false or null exists too, so ask $found, not the value.
				$this->get( $key, $group, false, $found );
				if ( ! $found ) {
					return false;
				}
			}
			return $this->set( $key, $data, $group, $expire );
		}

		public function set( $key, $data, $group = 'default', $expire = 0 ) {
			$db = $this->db_transient_group( $this->group( $group ) );
			if ( '' !== $db ) {
				return $this->db_transient_set( $key, $data, $db, $expire );
			}
			if ( $this->generation_pending ) {
				$this->take_floor( $key, $data, $group );
			}
			if ( null !== $this->ext_keycheck && $this->ext_key_refused( 'set', $key, $group, gettype( $data ), $data ) ) {
				return false;
			}
			$id = $this->full_key( $key, $group );
			if ( is_object( $data ) ) {
				$data = clone $data;
			}
			$this->cache[ $id ] = $data;

			if ( $this->is_persistent_group( $group ) ) {
				$stored         = false;
				$threw          = false;
				$refused_before = $this->write_refusal_count;
				$expire = $this->lifetime( $group, $expire );
				$own    = null === $this->ext_keys ? null : $this->ext_key( $key, $group );
				// A store sees its own key's writes; everyone else hears of them.
				if ( null !== $this->ext_change && null === $own ) {
					$this->ext_changed( $id );
				}
				try {
					$written = null === $own ? null : $this->ext_key_write( $own, $id, $data, (int) $expire );
					if ( null !== $written ) {
						// A store that missed Redis's refusal of one of its
						// commands still did not persist the value.
						$stored = $written && $refused_before === $this->write_refusal_count;
					} elseif ( 'redis' === $this->backend ) {
						$payload = $this->encode( $data );
						$cmd     = $expire > 0
							? array( 'SETEX', $this->bid( $id ), (string) (int) $expire, $payload )
							: array( 'SET', $this->bid( $id ), $payload );
						$replies = $this->redis_write( array( $cmd ), array( $id ) );
						$stored  = is_array( $replies ) && true === $replies[0];
					} else {
						$stored = (bool) $this->mc_result( $this->conn->set( $this->bid( $id ), $this->encode( $data ), $this->mc_expire( (int) $expire ) ) );
					}
				} catch ( \Throwable $e ) {
					$threw = true;
				}
				if ( ! $stored ) {
					// The backend may still hold the PREVIOUS value for this
					// key (classic: memcached rejecting an alloptions blob
					// over its item-size limit). The DB now has the new value;
					// leaving the old one here would serve stale data to every
					// later request — e.g. a settings change confirmed over
					// REST/MCP that the dashboard never shows. Evict so
					// readers fall back to the database.
					try {
						$this->backend_delete( $id );
					} catch ( \Throwable $e ) {
						unset( $e );
					}
					if ( ! $this->persistent ) {
						// The write timed out or the connection dropped: the
						// old value may still be there once Redis answers.
						$this->note_lost_write( $group );
					}
				}
				// Return value when the backend is down or timed out: the
				// runtime cache accepted the value, the DB holds the truth for
				// later requests (we evicted the stale copy above), and
				// callers that treat false as "the write was lost" would retry
				// against a dead server. So that case reports success and
				// surfaces through the degraded flag. A write Redis answered
				// and refused is reported as false below.
				if ( ! $stored ) {
					// Redis answered with an error (out of memory under
					// noeviction, READONLY replica, NOPERM): the caller must
					// know the value did not persist. It stays in this
					// request's cache. (#977)
					if ( $refused_before !== $this->write_refusal_count ) {
						return false;
					}
					$this->degraded = true;
				}
				return true;
			}
			$this->note_lost_write( $group );
			return true;
		}

		/** One hit, in the totals and in its group's row of the insights. (#937) */
		private function count_hit( $group, $n = 1 ) {
			$this->cache_hits          += $n;
			$this->group_hits[ $group ] = ( $this->group_hits[ $group ] ?? 0 ) + $n;
		}

		/** One miss, in the totals and in its group's row of the insights. (#937) */
		private function count_miss( $group, $n = 1 ) {
			$this->cache_misses          += $n;
			$this->group_misses[ $group ] = ( $this->group_misses[ $group ] ?? 0 ) + $n;
		}

		public function get( $key, $group = 'default', $force = false, &$found = null ) {
			/*
			 * A page makes a few thousand of these calls, most of them answered
			 * from this request's copy. On that path group(), full_key(),
			 * in_runtime(), count_hit() and db_transient_group() cost more as
			 * calls than the work they do, so it does the same work inline
			 * (#1159). Keep them in step with those helpers.
			 */
			$g = '' === (string) $group ? 'default' : (string) $group;
			if ( ! $this->persistent && ( 'transient' === $g || 'site-transient' === $g ) ) {
				$db = $this->db_transient_group( $g );
				if ( '' !== $db ) {
					return $this->db_transient_get( $key, $db, $force, $found );
				}
			}
			if ( null !== $this->ext_keycheck && $this->ext_key_refused( 'get', $key, $group, '' ) ) {
				$found = false;
				$this->count_miss( $group );
				return false;
			}
			$id = $this->salt . ':' . ( isset( $this->global_groups[ $g ] ) ? 0 : $this->blog_prefix ) . ':' . $g . ':' . $key;

			if ( ! $force && ( isset( $this->cache[ $id ] ) || array_key_exists( $id, $this->cache ) ) ) {
				$found = true;
				++$this->cache_hits;
				$this->group_hits[ $group ] = ( $this->group_hits[ $group ] ?? 0 ) + 1;
				$val = $this->cache[ $id ];
				return is_object( $val ) ? clone $val : $val;
			}

			if ( $this->is_persistent_group( $group ) ) {
				$own = null === $this->ext_keys ? null : $this->ext_key( $key, $group );
				if ( null !== $own ) {
					$val = $this->ext_key_read( $own, $id, $hit );
					if ( null !== $hit ) {
						if ( $hit ) {
							$this->cache[ $id ] = $val;
							$found              = true;
							$this->count_hit( $group );
							return is_object( $val ) ? clone $val : $val;
						}
						$found = false;
						$this->count_miss( $group );
						return false;
					}
					// The store failed and was detached: read it plainly.
				}
				if ( $force ) {
					// A forced read checks what another request may have
					// changed since this one started (a lock, a "busy" flag),
					// so no copy taken earlier may answer it, now or on a
					// later read that this one leaves uncached. (#1025)
					if ( null !== $this->ext_change ) {
						$this->ext_changed( $id );
					}
					$raw = null;
				} else {
					$raw = null === $this->ext_lookup ? null : $this->ext_lookup_call( $id );
				}
				if ( false === $raw ) {
					$found = false;
					$this->count_miss( $group );
					return false;
				}
				try {
					if ( null !== $raw ) {
						// Answered by the lookup; a payload it cannot decode is read again.
						$val = $this->decode( $raw, $ok );
						if ( $ok ) {
							$this->cache[ $id ] = $val;
							$found              = true;
							$this->count_hit( $group );
							return is_object( $val ) ? clone $val : $val;
						}
					}
					if ( 'redis' === $this->backend ) {
						$raw = $this->redis_read( array( $id ), $force );
						$raw = $raw[ $id ] ?? false;
					} else {
						$raw = $this->mc_result( $this->conn->get( $this->bid( $id ) ) );
					}
					if ( false !== $raw && null !== $raw ) {
						$val = $this->decode( $raw, $ok );
						if ( $ok ) {
							$this->cache[ $id ] = $val;
							$found              = true;
							$this->count_hit( $group );
							return is_object( $val ) ? clone $val : $val;
						}
						$this->unreadable[ $id ] = true;
					}
				} catch ( \Throwable $e ) {
					// fall through to miss
				}
			} elseif ( null !== $this->ro && $this->readonly_group( $group ) ) {
				// A key an extension keeps in a shape of its own (the options
				// hash) is not under its plain id on the replica: ask the
				// extension, whose seam reads go to the replica. Otherwise the
				// miss is followed by a write, which ends the replica reads
				// for the page on its very first get_option().
				$own = null === $this->ext_keys ? null : $this->ext_key( $key, $group );
				if ( null !== $own ) {
					$val = $this->ext_key_read( $own, $id, $hit );
					if ( true === $hit ) {
						$this->cache[ $id ] = $val;
						$found              = true;
						++$this->cache_hits;
						return is_object( $val ) ? clone $val : $val;
					}
					$found = false;
					++$this->cache_misses;
					return false;
				}
				$raw = $this->readonly_read( array( $id ) );
				$raw = $raw[ $id ] ?? false;
				if ( is_string( $raw ) ) {
					$val = $this->decode( $raw, $ok );
					if ( $ok ) {
						$this->cache[ $id ] = $val;
						$found              = true;
						$this->count_hit( $group );
						return is_object( $val ) ? clone $val : $val;
					}
				}
			}

			$found = false;
			$this->count_miss( $group );
			return false;
		}

		/**
		 * Read several keys: the ones already in this request's cache are
		 * served locally, the rest come back in one MGET / getMulti instead
		 * of a round trip each. WordPress primes posts, meta and terms this
		 * way, so a page asks for hundreds of keys in a handful of calls.
		 * (#800)
		 */
		public function get_multiple( $keys, $group = 'default', $force = false ) {
			$db = $this->db_transient_group( $this->group( $group ) );
			if ( '' !== $db ) {
				$out = array();
				foreach ( (array) $keys as $key ) {
					$out[ $key ] = $this->db_transient_get( $key, $db, $force, $found );
				}
				return $out;
			}
			if ( null !== $this->ext_keycheck ) {
				$refused = $this->ext_keys_refused( 'get', array_flip( array_map( 'strval', (array) $keys ) ), $group, false );
				if ( ! empty( $refused ) ) {
					$rest = array();
					foreach ( (array) $keys as $key ) {
						if ( ! isset( $refused[ (string) $key ] ) ) {
							$rest[] = $key;
						}
					}
					$found = empty( $rest ) ? array() : $this->get_multiple_checked( $rest, $group, $force );
					$out   = array();
					foreach ( (array) $keys as $key ) {
						$out[ $key ] = isset( $refused[ (string) $key ] ) ? false : ( $found[ $key ] ?? false );
					}
					return $out;
				}
			}
			return $this->get_multiple_checked( $keys, $group, $force );
		}

		/** get_multiple() after the on_key() checks. */
		private function get_multiple_checked( $keys, $group, $force ) {
			$out     = array();
			$missing = array(); // full id => caller's key.

			// Inline for the reason get() gives. (#1159)
			$g = '' === (string) $group ? 'default' : (string) $group;
			foreach ( (array) $keys as $key ) {
				if ( null !== $this->ext_keys && null !== $this->ext_key( $key, $group ) ) {
					$out[ $key ] = $this->get( $key, $group, $force );
					continue;
				}
				$id = $this->salt . ':' . ( isset( $this->global_groups[ $g ] ) ? 0 : $this->blog_prefix ) . ':' . $g . ':' . $key;
				if ( ! $force && ( isset( $this->cache[ $id ] ) || array_key_exists( $id, $this->cache ) ) ) {
					++$this->cache_hits;
					$this->group_hits[ $group ] = ( $this->group_hits[ $group ] ?? 0 ) + 1;
					$val         = $this->cache[ $id ];
					$out[ $key ] = is_object( $val ) ? clone $val : $val;
					continue;
				}
				$out[ $key ]    = false;
				$missing[ $id ] = $key;
			}

			if ( ! empty( $missing ) && $this->is_persistent_group( $group ) ) {
				$known = array(); // Misses the lookup answered: no round trip, still misses.
				if ( $force && null !== $this->ext_change ) {
					// See get(): no earlier copy answers a forced read. (#1025)
					foreach ( $missing as $id => $key ) {
						$this->ext_changed( $id );
					}
				}
				if ( null !== $this->ext_lookup && ! $force ) {
					foreach ( $missing as $id => $key ) {
						$raw = $this->ext_lookup_call( $id );
						if ( false === $raw ) {
							$known[ $id ] = $key;
							unset( $missing[ $id ] );
						} elseif ( null !== $raw ) {
							$val = $this->decode( $raw, $ok );
							if ( $ok ) {
								$this->cache[ $id ] = $val;
								$this->count_hit( $group );
								$out[ $key ] = is_object( $val ) ? clone $val : $val;
								unset( $missing[ $id ] );
							}
						}
					}
				}
				try {
					$raw = empty( $missing ) ? array() : $this->backend_get_multi( array_keys( $missing ), $force );
				} catch ( \Throwable $e ) {
					$raw = array(); // Backend trouble reads as misses.
				}
				foreach ( $raw as $id => $value ) {
					if ( ! isset( $missing[ $id ] ) || false === $value || null === $value ) {
						continue;
					}
					$val = $this->decode( $value, $ok );
					if ( ! $ok ) {
						$this->unreadable[ $id ] = true;
						continue;
					}
					$this->cache[ $id ] = $val;
					$this->count_hit( $group );
					$out[ $missing[ $id ] ] = is_object( $val ) ? clone $val : $val;
					unset( $missing[ $id ] );
				}
				$missing += $known;
			} elseif ( ! empty( $missing ) && null !== $this->ro && $this->readonly_group( $group ) ) {
				foreach ( $this->readonly_read( array_keys( $missing ) ) as $id => $value ) {
					if ( ! is_string( $value ) ) {
						continue;
					}
					$val = $this->decode( $value, $ok );
					if ( $ok ) {
						$this->cache[ $id ] = $val;
						$this->count_hit( $group );
						$out[ $missing[ $id ] ] = is_object( $val ) ? clone $val : $val;
						unset( $missing[ $id ] );
					}
				}
			}

			if ( $missing ) {
				$this->count_miss( $group, count( $missing ) );
			}
			return $out;
		}

		/**
		 * Store several values with one pipelined round trip on Redis (one
		 * setMulti on ext-memcached). The runtime cache takes every value.
		 * A key the backend refused is reported false and evicted so no
		 * reader gets the previous value.
		 */
		public function set_multiple( array $data, $group = 'default', $expire = 0 ) {
			$db = $this->db_transient_group( $this->group( $group ) );
			if ( '' !== $db ) {
				$out = array();
				foreach ( $data as $key => $value ) {
					$out[ $key ] = $this->db_transient_set( $key, $value, $db, $expire );
				}
				return $out;
			}
			if ( null !== $this->ext_keycheck ) {
				$refused = $this->ext_keys_refused( 'set', $data, $group, true );
				if ( ! empty( $refused ) ) {
					return $this->merge_refused( $data, $refused, $this->set_multiple_checked( array_diff_key( $data, $refused ), $group, $expire ) );
				}
			}
			return $this->set_multiple_checked( $data, $group, $expire );
		}

		/** set_multiple() after the on_key() checks. */
		private function set_multiple_checked( array $data, $group, $expire ) {
			if ( empty( $data ) ) {
				return array();
			}
			if ( ! $this->is_persistent_group( $group ) ) {
				$out = array();
				foreach ( $data as $key => $value ) {
					$out[ $key ] = $this->set( $key, $value, $group, $expire );
				}
				return $out;
			}

			$expire      = $this->lifetime( $group, $expire );
			$out         = array();
			$payloads    = array();
			$caller_keys = array();
			foreach ( $data as $key => $value ) {
				if ( null !== $this->ext_keys && null !== $this->ext_key( $key, $group ) ) {
					$out[ $key ] = $this->set( $key, $value, $group, $expire );
					continue;
				}
				$id = $this->full_key( $key, $group );
				if ( null !== $this->ext_change ) {
					$this->ext_changed( $id );
				}
				if ( is_object( $value ) ) {
					$value = clone $value;
				}
				$this->cache[ $id ] = $value;
				$payloads[ $id ]    = $this->encode( $value );
				$caller_keys[ $id ] = $key;
				$out[ $key ]        = true;
			}

			if ( empty( $payloads ) ) {
				return $out;
			}

			try {
				$failed = $this->backend_set_multi( $payloads, (int) $expire );
			} catch ( \Throwable $e ) {
				$failed = $this->backend_set_individual( $payloads, (int) $expire );
			}
			if ( ! empty( $failed ) ) {
				foreach ( $failed as $id ) {
					$out[ $caller_keys[ $id ] ] = false;
				}
				// See set(): the backend may still hold the previous value.
				foreach ( $failed as $id ) {
					try {
						$this->backend_delete( $id );
					} catch ( \Throwable $e ) {
						break;
					}
					if ( ! $this->persistent ) {
						break;
					}
				}
				if ( ! $this->persistent ) {
					$this->note_lost_write( $group );
				}
				$this->degraded = true;
			}
			return $out;
		}

		/**
		 * Add several values: SET NX for each key, pipelined into one round
		 * trip on Redis. A key already present, in this request or in the
		 * backend, is left alone and reported false, exactly as add() does.
		 */
		public function add_multiple( array $data, $group = 'default', $expire = 0 ) {
			if ( '' !== $this->db_transient_group( $this->group( $group ) ) ) {
				$out = array();
				foreach ( $data as $key => $value ) {
					$out[ $key ] = $this->add( $key, $value, $group, $expire );
				}
				return $out;
			}
			if ( null !== $this->ext_keycheck && ! wp_suspend_cache_addition() ) {
				$refused = $this->ext_keys_refused( 'add', $data, $group, true );
				if ( ! empty( $refused ) ) {
					$rest = array_diff_key( $data, $refused );
					return $this->merge_refused( $data, $refused, empty( $rest ) ? array() : $this->add_multiple_checked( $rest, $group, $expire ) );
				}
			}
			return $this->add_multiple_checked( $data, $group, $expire );
		}

		/** add_multiple() after the on_key() checks. */
		private function add_multiple_checked( array $data, $group, $expire ) {
			$out = array();
			if ( wp_suspend_cache_addition() ) {
				foreach ( $data as $key => $unused ) {
					$out[ $key ] = false;
				}
				return $out;
			}
			if ( 'redis' !== $this->backend || ! $this->conn || ! $this->is_persistent_group( $group ) ) {
				foreach ( $data as $key => $value ) {
					$out[ $key ] = $this->add( $key, $value, $group, $expire );
				}
				return $out;
			}

			$expire  = $this->lifetime( $group, $expire );
			$pending = array(); // full id => array( key, value ).
			foreach ( $data as $key => $value ) {
				if ( null !== $this->ext_keys && null !== $this->ext_key( $key, $group ) ) {
					$out[ $key ] = $this->add( $key, $value, $group, $expire );
					continue;
				}
				$id = $this->full_key( $key, $group );
				if ( null !== $this->ext_change ) {
					$this->ext_changed( $id );
				}
				if ( $this->in_runtime( $id ) || isset( $pending[ $id ] ) ) {
					$out[ $key ] = false;
					continue;
				}
				if ( is_object( $value ) ) {
					$value = clone $value;
				}
				$pending[ $id ] = array( $key, $value );
				$out[ $key ]    = false;
			}
			if ( empty( $pending ) ) {
				return $out;
			}

			$commands = array();
			foreach ( $pending as $id => $entry ) {
				$commands[ $id ] = $this->encode( $entry[1] );
			}
			$refused_before = $this->write_refusal_count;
			try {
				$stored = $this->redis_add_multi( $commands, (int) $expire );
			} catch ( \Throwable $e ) {
				$stored = null;
			}
			if ( null === $stored && $refused_before !== $this->write_refusal_count ) {
				// Refused as a batch: keep the values for this request, and do
				// not send each one again to a Redis that is refusing writes.
				foreach ( $pending as $id => $entry ) {
					$this->cache[ $id ] = $entry[1];
				}
				return $out;
			}
			if ( null === $stored ) {
				// The pipeline failed as a whole: fall back to add() per key,
				// which has its own runtime-only path for a dead backend.
				foreach ( $pending as $entry ) {
					$out[ $entry[0] ] = $this->add( $entry[0], $entry[1], $group, $expire );
				}
				return $out;
			}
			foreach ( $pending as $id => $entry ) {
				if ( ! empty( $stored[ $id ] ) ) {
					$this->cache[ $id ] = $entry[1];
					$out[ $entry[0] ]   = true;
				} elseif ( array_key_exists( $id, $stored ) && null === $stored[ $id ] ) {
					// Refused, not taken: kept for this request and reported
					// false, as add() does. (#977)
					$this->cache[ $id ] = $entry[1];
				}
			}
			return $out;
		}

		/**
		 * Delete several keys, pipelined into one round trip on Redis.
		 */
		public function delete_multiple( array $keys, $group = 'default' ) {
			$db = $this->db_transient_group( $this->group( $group ) );
			if ( '' !== $db ) {
				$out = array();
				foreach ( $keys as $key ) {
					$out[ $key ] = $this->db_transient_delete( $key, $db );
				}
				return $out;
			}
			if ( null !== $this->ext_keycheck ) {
				$refused = $this->ext_keys_refused( 'delete', array_flip( array_map( 'strval', $keys ) ), $group, false );
				if ( ! empty( $refused ) ) {
					$rest = array();
					foreach ( $keys as $key ) {
						if ( ! isset( $refused[ (string) $key ] ) ) {
							$rest[] = $key;
						}
					}
					$done = empty( $rest ) ? array() : $this->delete_multiple_checked( $rest, $group );
					$out  = array();
					foreach ( $keys as $key ) {
						$out[ $key ] = isset( $refused[ (string) $key ] ) ? false : ( $done[ $key ] ?? false );
					}
					return $out;
				}
			}
			return $this->delete_multiple_checked( $keys, $group );
		}

		/** delete_multiple() after the on_key() checks. */
		private function delete_multiple_checked( array $keys, $group ) {
			if ( count( $keys ) < 2 || 'redis' !== $this->backend || ! $this->conn || ! $this->is_persistent_group( $group ) ) {
				$out = array();
				foreach ( $keys as $key ) {
					$out[ $key ] = $this->delete( $key, $group );
				}
				return $out;
			}

			$ids = array();
			foreach ( $keys as $key ) {
				$id = $this->full_key( $key, $group );
				unset( $this->cache[ $id ] );
				if ( null !== $this->ext_change ) {
					$this->ext_changed( $id );
				}
				$ids[ $id ] = $key;
			}
			$out = array();
			try {
				$replies = $this->redis_delete_multi( array_keys( $ids ) );
			} catch ( \Throwable $e ) {
				$replies = false;
			}
			if ( ! is_array( $replies ) && ! $this->persistent ) {
				$this->note_lost_write( $group );
			}
			$i = 0;
			foreach ( $ids as $key ) {
				// A dead backend reports true, like delete() does.
				$out[ $key ] = is_array( $replies ) ? (bool) ( $replies[ $i ] ?? false ) : true;
				++$i;
			}
			return $out;
		}

		public function delete( $key, $group = 'default' ) {
			$db = $this->db_transient_group( $this->group( $group ) );
			if ( '' !== $db ) {
				return $this->db_transient_delete( $key, $db );
			}
			if ( null !== $this->ext_keycheck && $this->ext_key_refused( 'delete', $key, $group, '' ) ) {
				return false;
			}
			$id = $this->full_key( $key, $group );
			unset( $this->cache[ $id ] );
			if ( $this->is_persistent_group( $group ) ) {
				// A DEL removes a key whatever its Redis type, so a key an
				// extension stores its own way needs only the notice. Its
				// plain id goes too: a store detached mid-request falls back
				// to it.
				$own = null === $this->ext_keys ? null : $this->ext_key( $key, $group );
				if ( null !== $this->ext_change ) {
					$this->ext_changed( null === $own ? $id : $own[2] );
				}
				try {
					$deleted = null === $own ? (bool) $this->backend_delete( $id ) : $this->delete_owned( $id, $own[2] );
				} catch ( \Throwable $e ) {
					$deleted = true;
				}
				if ( $this->persistent ) {
					return $deleted;
				}
			}
			$this->note_lost_write( $group );
			return true;
		}

		public function incr( $key, $offset = 1, $group = 'default' ) {
			return $this->add_to_number( $key, (int) $offset, $group );
		}

		public function decr( $key, $offset = 1, $group = 'default' ) {
			return $this->add_to_number( $key, -(int) $offset, $group );
		}

		/**
		 * Add $by to a stored number, as WordPress core's cache does: a
		 * missing key gives false, a value that is not a number counts as 0,
		 * and the result never goes below 0.
		 *
		 * A stored int changes with one INCRBY or DECRBY, so two requests
		 * counting at once both land. Anything else is read, computed here
		 * and written back as an int.
		 *
		 * @return int|float|false
		 */
		private function add_to_number( $key, $by, $group ) {
			$db = $this->db_transient_group( $this->group( $group ) );
			if ( '' !== $db ) {
				return $this->db_transient_add_to_number( $key, $by, $db );
			}
			if ( null !== $this->ext_keycheck && $this->ext_key_refused( $by >= 0 ? 'incr' : 'decr', $key, $group, '' ) ) {
				return false;
			}
			$id = $this->full_key( $key, $group );
			$this->settle_generation();
			$current = $this->get( $key, $group, false, $found );
			if ( ! $found ) {
				return false;
			}
			if ( is_int( $current ) && ( ( $by > 0 && $current > PHP_INT_MAX - $by ) || ( $by < 0 && $current < PHP_INT_MIN - $by ) ) ) {
				// Past PHP's integer range the sum turns into a float, and
				// Memcached wraps at 2^64: the counter would read as a wrong
				// number. Leave it as it is.
				return false;
			}
			if ( is_int( $current ) && $this->is_persistent_group( $group ) ) {
				if ( null !== $this->ext_change ) {
					$this->ext_changed( $id );
				}
				$refused_before = $this->write_refusal_count;
				try {
					$new = $by >= 0 ? $this->backend_incr( $id, $by ) : $this->backend_decr( $id, -$by );
				} catch ( \Throwable $e ) {
					$new = false;
				}
				if ( false === $new && $refused_before !== $this->write_refusal_count ) {
					// Redis refused the change: a SET of the sum would be
					// refused too, and the caller must not read it as done.
					return false;
				}
				if ( false !== $new ) {
					$new = (int) $new;
					if ( $new < 0 ) {
						// Redis counts below zero; Memcached stops at 0. INCRBY
						// back up keeps the key's TTL, where a SET would drop it.
						try {
							$this->backend_incr( $id, -$new );
						} catch ( \Throwable $e ) {
							unset( $e );
						}
						$new = 0;
					}
					$this->cache[ $id ] = $new;
					return $new;
				}
			}
			$new = ( is_numeric( $current ) ? $current : 0 ) + $by;
			if ( $new < 0 ) {
				$new = 0;
			}
			// A refused write must not read as a counter that moved.
			return $this->set( $key, $new, $group ) ? $new : false;
		}

		/** @var string Normalized failure code for the last flush in this request. */
		private $flush_failure = '';

		public function flush_failure_reason(): string {
			return $this->flush_failure ?: 'failed';
		}

		private function record_flush_failure( string $message ): void {
			$this->flush_failure = preg_match( '/NOPERM|permission(?:s)?[ -]denied/i', $message ) ? 'permission_denied' : 'failed';
		}

		public function flush() {
			// Lets code veto a full flush; anything but null is returned as
			// the flush result and the cache is left alone.
			$veto = function_exists( 'apply_filters' ) ? apply_filters( 'xspeed_oc_pre_flush', null ) : null;
			if ( null !== $veto ) {
				$this->flushed( 'full', '', (bool) $veto, true );
				return (bool) $veto;
			}
			$ok = $this->flush_now();
			$this->flushed( 'full', '', $ok, false );
			return $ok;
		}

		/**
		 * Tell listeners (the flush log) that a flush ran or was vetoed.
		 * Before plugins load nothing is listening, which costs nothing.
		 */
		private function flushed( $scope, $group, $ok, $vetoed ) {
			if ( function_exists( 'do_action' ) ) {
				do_action( 'xspeed_oc_flushed', $scope, (string) $group, (bool) $ok, (bool) $vetoed );
			}
		}

		private function flush_now() {
			$this->flush_failure = '';
			$this->cache = array();
			if ( null !== $this->ext_change ) {
				$this->ext_changed( null );
			}
			if ( $this->persistent && $this->conn ) {
				try {
					if ( method_exists( $this->conn, 'clearLastError' ) ) {
						$this->conn->clearLastError();
					}
					$ok = (bool) $this->backend_flush();
					if ( ! $ok && ! $this->persistent ) {
						// The flush met a timeout or a dropped connection and
						// tripped the breaker on the way, without throwing.
						$this->note_lost_write( null );
						return false;
					}
					if ( ! $ok && '' === $this->flush_failure && method_exists( $this->conn, 'getLastError' ) ) {
						$this->record_flush_failure( (string) $this->conn->getLastError() );
					}
					return $ok;
				} catch ( \Throwable $e ) {
					$this->record_flush_failure( $e->getMessage() );
					if ( ! $this->connection_alive() ) {
						$this->fail( $this->transport_reason( $e ) );
						$this->note_lost_write( null );
					}
					return false;
				}
			}
			$this->note_lost_write( null );
			return true;
		}

		/**
		 * Leave the lost-write marker when a write meant for the backend did
		 * not reach it. Non-persistent groups never go to the backend, so
		 * they need no marker; null means every group (a flush).
		 *
		 * The marker is written at the first lost write and again at the
		 * end of the request, so writes made after another request already
		 * recovered are still covered.
		 *
		 * @param string|null $group Cache group, or null for all groups.
		 * @return void
		 */
		private function note_lost_write( $group ) {
			if ( $this->persistent ) {
				return;
			}
			if ( null !== $group && isset( $this->non_persistent_groups[ $this->group( $group ) ] ) ) {
				return;
			}
			if ( null !== $this->ro ) {
				// The replica cannot have this write, so this page reads its
				// own cache from now on.
				$this->readonly_stop( false );
				$this->failover = 'wrote';
			}
			if ( ! $this->window_noted && ( 'replication' === $this->topo_mode || 'sentinel' === $this->topo_mode ) ) {
				// Any lost write starts the window, also one from a page that
				// lost the primary mid-way or never found a replica: other
				// pages read the replica for the window only. Also with
				// failover off: switched on later in the same outage, it must
				// not read a replica that misses this write with a fresh window.
				$this->window_noted = true;
				if ( null === $this->topology_cache_get( $this->readonly_id() ) ) {
					$this->topology_cache_set( $this->readonly_id(), array( 'since' => time() ), 86400 );
				}
			}
			$this->leave_lost_marker();
		}

		/**
		 * Write the lost-write marker now and again at the end of the
		 * request. Also used while Redis is in use, for a write it refused
		 * whose old copy it kept (see note_refusal()).
		 *
		 * @return void
		 */
		private function leave_lost_marker() {
			if ( $this->lost_noted || '' === $this->lost_marker ) {
				return;
			}
			$this->lost_noted = true;
			$this->touch_lost_marker();
			register_shutdown_function( array( $this, 'touch_lost_marker' ) );
		}

		/** @return void */
		public function touch_lost_marker() {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_touch -- runs before WordPress; a read-only wp-content must not warn on every page.
			@touch( $this->lost_marker );
		}

		/**
		 * Move to a new generation when an earlier request wrote while the
		 * backend was not in use, then remove the marker. The database got
		 * those writes and the backend did not, so every value it holds may
		 * be stale. The marker stays when the move fails, and the next
		 * request tries again.
		 *
		 * @return void
		 */
		private function recover_lost_writes() {
			if ( '' === $this->lost_marker || ! @is_file( $this->lost_marker ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir must not warn on every page.
				return;
			}
			try {
				$moved = (bool) $this->backend_flush();
			} catch ( \Throwable $e ) {
				$moved = false;
			}
			if ( $moved ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- another request may have removed it first.
				@unlink( $this->lost_marker );
				// The primary is back and renewed: the next outage gets a
				// window of its own. Whatever the failover setting is now: a
				// window left from an outage that ran with it on would end
				// the next outage's replica reads before they start.
				$this->topology_cache_set( $this->readonly_id(), null );
				return;
			}
			if ( $this->persistent ) {
				// Redis answers but would not retire the old values: reading
				// on would serve them. This page uses its own cache, and the
				// backoff spaces out the next attempts.
				$this->fail( 'stale_after_outage' );
			}
		}

		// --- Extensions (#980) -------------------------------------------
		// Every call into extension code goes through one of the ext_*
		// methods below, inside try/catch. An extension that throws is
		// detached for the rest of the request and the cache carries on
		// as if it had never loaded; the reason is kept for status.

		/** phpredis options connection_options() may set, by name. */
		const CONNECTION_OPTIONS = array(
			'tcp_keepalive'     => 'OPT_TCP_KEEPALIVE',
			'max_retries'       => 'OPT_MAX_RETRIES',
			'backoff_algorithm' => 'OPT_BACKOFF_ALGORITHM',
			'backoff_base'      => 'OPT_BACKOFF_BASE',
			'backoff_cap'       => 'OPT_BACKOFF_CAP',
		);

		/**
		 * Put before the key of a key an own_key() store holds, so the store
		 * never writes where the plain drop-in reads. A value the store left
		 * behind (a hash, say) then cannot sit under the plain key once the
		 * extension is gone, where add()'s SET NX would never replace it.
		 * It stays inside the group, so a group or site flush still deletes it.
		 */
		const OWN_KEY_MARK = 'xspeed-own:';

		/** Redis commands an extension may send, with their argument count (negative: at least). */
		const SEAM_COMMANDS = array(
			'GET'     => 2,
			'SET'     => 3,
			'SETEX'   => 4,
			'DEL'     => 2,
			'HGETALL' => 2,
			'HMSET'   => -4,
			'HDEL'    => -3,
			'EXPIRE'  => 3,
		);

		/** @var bool True while on_command() listeners run, so their own commands raise no event. */
		private $ext_in_command = false;

		/**
		 * Load and attach the listed extension files.
		 *
		 * A file whose end time has passed is not included. The list is only
		 * rewritten on a sync, and nothing syncs when, say, a licence lapses
		 * on its own, so the time is checked here, on each request, with no
		 * database read. The next sync drops the entry.
		 *
		 * @param array  $files       Paths relative to the plugins folder.
		 * @param string $plugins_dir The plugins folder.
		 * @param array  $expires     End time of a file, Unix seconds keyed by file.
		 * @return void
		 */
		private function attach_extensions( array $files, $plugins_dir, array $expires = array() ) {
			$seam = new XSpeed_Object_Cache_Seam(
				function ( $op, array $args ) {
					return $this->{ 'seam_' . $op }( ...$args );
				}
			);
			$count = 0;
			foreach ( $files as $rel ) {
				if ( ! is_string( $rel ) || isset( $this->extensions[ $rel ] ) ) {
					continue;
				}
				if ( ++$count > self::EXTENSION_MAX ) {
					$this->extension_result( $rel, 'skipped', 'too_many' );
					continue;
				}
				if ( isset( $expires[ $rel ] ) ) {
					$end = (int) $expires[ $rel ];
					if ( $end <= 0 || time() >= $end ) {
						// An expected state, not a fault: no failure row is
						// written, and status reads it from this request.
						$this->extensions[ $rel ] = array(
							'state'  => 'expired',
							'reason' => $end > 0 ? gmdate( 'Y-m-d H:i:s', $end ) . ' UTC' : 'invalid_time',
						);
						continue;
					}
				}
				$path = $this->extension_path( $rel, $plugins_dir, $reason );
				if ( '' === $path ) {
					$this->extension_result( $rel, 'skipped', $reason );
					continue;
				}
				$this->extensions[ $rel ] = array(
					'state'  => 'loaded',
					'reason' => '',
				);
				$this->ext_attaching      = $rel;
				$state                    = 'loaded';
				$why                      = '';
				try {
					$ext = xspeed_oc_include_extension( $path );
					if ( ! $ext instanceof XSpeed_Object_Cache_Extension ) {
						$state = 'failed';
						$why   = 'not_an_extension';
					} else {
						$answer = $ext->attach( $seam );
						if ( true !== $answer ) {
							$state = 'refused';
							$why   = is_string( $answer ) && '' !== $answer ? self::ext_text( $answer ) : 'declined';
						}
					}
				} catch ( \Throwable $e ) {
					$state = 'failed';
					$why   = 'attach: ' . self::ext_message( $e );
				}
				$this->ext_attaching = '';
				if ( 'loaded' !== $state ) {
					$this->ext_detach( $rel );
					$this->extension_result( $rel, $state, $why );
				}
			}
		}

		/**
		 * The real path of a listed file, or '' with the reason it is
		 * skipped. The entry names a file inside one plugin's folder. That
		 * folder may be a symlink, as development checkouts often are, but
		 * nothing inside it may lead out: the file's real path must sit in
		 * the folder's real path.
		 *
		 * @param string $rel         Path relative to the plugins folder.
		 * @param string $plugins_dir The plugins folder.
		 * @param string $reason      Set to invalid_path, missing,
		 *                            outside_plugins or unreadable.
		 * @return string
		 */
		private function extension_path( $rel, $plugins_dir, &$reason ) {
			$reason = '';
			if ( '' === $rel || false !== strpos( $rel, "\0" ) || false !== strpos( $rel, '\\' )
				|| ! preg_match( '#\A[^/]+/.+\.php\z#', $rel ) || preg_match( '#(?:\A|/)\.\.?(?:/|\z)#', $rel ) ) {
				$reason = 'invalid_path';
				return '';
			}
			$dir  = rtrim( (string) $plugins_dir, '/' );
			$full = $dir . '/' . $rel;
			if ( ! @is_file( $full ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir must not warn on every page.
				$reason = 'missing';
				return '';
			}
			$base = @realpath( $dir . '/' . strstr( $rel, '/', true ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
			$real = @realpath( $full ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
			if ( false === $base || false === $real || 0 !== strpos( $real, $base . DIRECTORY_SEPARATOR ) ) {
				$reason = 'outside_plugins';
				return '';
			}
			if ( ! @is_readable( $real ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
				$reason = 'unreadable';
				return '';
			}
			return $real;
		}

		/** Record what became of a file and queue the status report. */
		private function extension_result( $rel, $state, $reason ) {
			$this->extensions[ $rel ] = array(
				'state'  => (string) $state,
				'reason' => (string) $reason,
			);
			if ( ! $this->ext_report_queued && function_exists( 'add_action' ) ) {
				$this->ext_report_queued = true;
				add_action( 'shutdown', array( $this, 'report_extensions' ), 1 );
			}
		}

		/** One line, no markup, at most 200 characters. */
		private static function ext_text( $text ) {
			// No WordPress formatting functions exist yet when the drop-in runs.
			return substr( trim( (string) preg_replace( array( '/<[^>]*>/', '/\s+/' ), array( '', ' ' ), (string) $text ) ), 0, 200 );
		}

		private static function ext_message( \Throwable $e ) {
			return self::ext_text( get_class( $e ) . ': ' . $e->getMessage() );
		}

		/** Remove every hook $owner registered. */
		private function ext_detach( $owner ) {
			$keep            = static function ( $hook ) use ( $owner ) {
				return $hook[0] !== $owner;
			};
			$this->ext_start = array_values( array_filter( $this->ext_start, $keep ) );
			if ( null !== $this->ext_lookup && $owner === $this->ext_lookup[0] ) {
				$this->ext_lookup = null;
			}
			if ( null !== $this->ext_codec && $owner === $this->ext_codec[0] ) {
				$this->ext_codec = null;
			}
			if ( null !== $this->ext_change ) {
				$this->ext_change = array_values( array_filter( $this->ext_change, $keep ) ) ?: null;
			}
			if ( null !== $this->ext_command ) {
				$this->ext_command = array_values( array_filter( $this->ext_command, $keep ) ) ?: null;
			}
			if ( null !== $this->ext_keycheck ) {
				$this->ext_keycheck = array_values( array_filter( $this->ext_keycheck, $keep ) ) ?: null;
			}
			if ( null !== $this->ext_keys ) {
				foreach ( $this->ext_keys as $group => $keys ) {
					$this->ext_keys[ $group ] = array_filter( $keys, $keep );
				}
				$this->ext_keys = array_filter( $this->ext_keys ) ?: null;
			}
			$this->ext_ttl = array_filter( $this->ext_ttl, $keep );
			unset( $this->ext_conn[ $owner ] );
			if ( null !== $this->topo_tuning && $owner === $this->topo_tuning[0] ) {
				$this->topo_tuning = null;
			}
		}

		/** An extension threw: detach it and keep the reason. */
		private function ext_guard( $owner, \Throwable $e, $where ) {
			$this->ext_detach( $owner );
			$this->extension_result( $owner, 'failed', $where . ': ' . self::ext_message( $e ) );
		}

		private function ext_live( $owner ) {
			return isset( $this->extensions[ $owner ] ) && 'loaded' === $this->extensions[ $owner ]['state'];
		}

		private function ext_run_start() {
			foreach ( $this->ext_start as $hook ) {
				if ( ! $this->persistent || ! $this->ext_live( $hook[0] ) ) {
					continue;
				}
				try {
					( $hook[1] )();
				} catch ( \Throwable $e ) {
					$this->ext_guard( $hook[0], $e, 'start' );
				}
			}
		}

		/** @param string|null $id Runtime id, or null for everything. */
		private function ext_changed( $id ) {
			foreach ( (array) $this->ext_change as $hook ) {
				if ( ! $this->ext_live( $hook[0] ) ) {
					continue;
				}
				try {
					( $hook[1] )( $id );
				} catch ( \Throwable $e ) {
					$this->ext_guard( $hook[0], $e, 'change' );
				}
			}
		}

		/**
		 * Run the on_key() checks for one call. Logs the first reason of the
		 * request, without the key, which may hold user data.
		 *
		 * @param string     $op    Operation.
		 * @param int|string $key   Cache key.
		 * @param string     $group Cache group.
		 * @param string     $type  gettype() of a written value, '' otherwise.
		 * @param mixed      $value The written value, null otherwise.
		 * @return bool True when a check that refuses gave a reason.
		 */
		private function ext_key_refused( $op, $key, $group, $type, $value = null ) {
			$group  = $this->group( $group );
			$refuse = false;
			$flags  = ( isset( $this->global_groups[ $group ] ) ? XSpeed_Object_Cache_Seam::GROUP_GLOBAL : 0 )
				| ( isset( $this->non_persistent_groups[ $group ] ) ? XSpeed_Object_Cache_Seam::GROUP_NON_PERSISTENT : 0 );
			foreach ( (array) $this->ext_keycheck as $hook ) {
				if ( ! $this->ext_live( $hook[0] ) ) {
					continue;
				}
				try {
					$reason = ( $hook[1] )( $op, $group, $key, $type, $flags, $value );
				} catch ( \Throwable $e ) {
					$this->ext_guard( $hook[0], $e, 'key' );
					continue;
				}
				if ( null === $reason || '' === $reason || ! is_scalar( $reason ) ) {
					continue;
				}
				$refuse = $refuse || $hook[2];
				if ( ! $this->keycheck_logged ) {
					$this->keycheck_logged = true;
					if ( ! function_exists( 'apply_filters' ) || apply_filters( 'xspeed_object_cache_log_key_check', true, $op, $group ) ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- at most once a request, and only while an extension asks for key checks.
						error_log( sprintf( '[xSpeed] Object cache key check (%s, group %s): %s%s', $op, self::ext_text( $group ), self::ext_text( (string) $reason ), $hook[2] ? ' The call was refused.' : '' ) );
					}
				}
			}
			return $refuse;
		}

		/**
		 * on_key() checks for each key of a multiple call.
		 *
		 * @param string $op         Operation.
		 * @param array  $data       Key => value.
		 * @param string $group      Cache group.
		 * @param bool   $with_types True when the values are written.
		 * @return array<string,true> Keys a check refused.
		 */
		private function ext_keys_refused( $op, array $data, $group, $with_types ) {
			$refused = array();
			foreach ( $data as $key => $value ) {
				if ( $this->ext_key_refused( $op, $key, $group, $with_types ? gettype( $value ) : '', $with_types ? $value : null ) ) {
					$refused[ (string) $key ] = true;
				}
				if ( null === $this->ext_keycheck ) {
					break;
				}
			}
			return $refused;
		}

		/** Results of a multiple write in the caller's order, false for each refused key. */
		private function merge_refused( array $data, array $refused, array $done ) {
			$out = array();
			foreach ( $data as $key => $unused ) {
				$out[ $key ] = isset( $refused[ (string) $key ] ) ? false : ( $done[ $key ] ?? false );
			}
			return $out;
		}

		/** @return string|false|null See XSpeed_Object_Cache_Seam::on_lookup(). */
		private function ext_lookup_call( $id ) {
			$hook = $this->ext_lookup;
			try {
				$raw = ( $hook[1] )( $id );
			} catch ( \Throwable $e ) {
				$this->ext_guard( $hook[0], $e, 'lookup' );
				return null;
			}
			return false === $raw || is_string( $raw ) ? $raw : null;
		}

		/**
		 * @return array{0:string,1:XSpeed_Object_Cache_Key_Store,2:string}|null
		 *         The store owning a key, and the id the store keeps it under.
		 */
		private function ext_key( $key, $group ) {
			$own = $this->ext_keys[ $this->group( $group ) ][ (string) $key ] ?? null;
			if ( null !== $own ) {
				$own[2] = $this->full_key( self::OWN_KEY_MARK . $key, $group );
			}
			return $own;
		}

		/**
		 * @param bool|null $hit Set to whether the store holds the key, null when it failed.
		 * @return mixed
		 */
		private function ext_key_read( array $own, $id, &$hit ) {
			$hit = null;
			try {
				$found = false;
				$value = $own[1]->read( $own[2], $found );
			} catch ( \Throwable $e ) {
				$this->ext_guard( $own[0], $e, 'read' );
				return false;
			}
			$hit = (bool) $found;
			return $hit ? $value : false;
		}

		/** @return bool|null Whether the store holds the value, null when it failed. */
		private function ext_key_write( array $own, $id, $value, $expire ) {
			try {
				return (bool) $own[1]->write( $own[2], $value, $expire );
			} catch ( \Throwable $e ) {
				$this->ext_guard( $own[0], $e, 'write' );
				return null;
			}
		}

		private function ext_encode( $payload ) {
			$codec = $this->ext_codec;
			try {
				$bytes = ( $codec[2] )( $payload );
			} catch ( \Throwable $e ) {
				$this->ext_guard( $codec[0], $e, 'encode' );
				return $payload;
			}
			return is_string( $bytes ) ? "\0" . $codec[1] . $bytes : $payload;
		}

		/** @return string|false The cache's own payload, or false when no codec can read $raw. */
		private function ext_decode( $raw ) {
			$codec = $this->ext_codec;
			if ( null === $codec || ! isset( $raw[1] ) || $raw[1] !== $codec[1] ) {
				return false;
			}
			try {
				$out = ( $codec[3] )( (string) substr( $raw, 2 ) );
			} catch ( \Throwable $e ) {
				$this->ext_guard( $codec[0], $e, 'decode' );
				return false;
			}
			return is_string( $out ) && '' !== $out && "\0" !== $out[0] ? $out : false;
		}

		/** @param int $start hrtime() at the start of the round trip. */
		private function ext_command_event( array $commands, $start, $ok ) {
			if ( $this->ext_in_command || null === $this->ext_command ) {
				return;
			}
			$seconds              = ( hrtime( true ) - $start ) / 1e9;
			$this->ext_in_command = true;
			foreach ( $this->ext_command as $hook ) {
				if ( ! $this->ext_live( $hook[0] ) ) {
					continue;
				}
				try {
					( $hook[1] )( $commands, $seconds, (bool) $ok );
				} catch ( \Throwable $e ) {
					$this->ext_guard( $hook[0], $e, 'command' );
				}
			}
			$this->ext_in_command = false;
		}

		/**
		 * The lifetime a write in $group is stored with: capped by an
		 * extension's group_lifetime(), then by maxttl. A cap gives a key
		 * with no expiry (0) the cap itself.
		 *
		 * @param string $group  Cache group.
		 * @param int    $expire Seconds the caller asked for, 0 for none.
		 * @return int
		 */
		private function lifetime( $group, $expire ) {
			$expire = (int) $expire;
			if ( $this->ext_ttl ) {
				$expire = $this->ext_expire( $group, $expire );
			}
			return $this->cap_lifetime( $expire );
		}

		/** @return int $expire capped by maxttl. */
		private function cap_lifetime( $expire ) {
			$expire = (int) $expire;
			return ( $this->maxttl > 0 && ( $expire <= 0 || $expire > $this->maxttl ) ) ? $this->maxttl : $expire;
		}

		/** The lifetime of a write in $group, capped by group_lifetime(). */
		private function ext_expire( $group, $expire ) {
			$group = $this->group( $group );
			if ( ! isset( $this->ext_ttl[ $group ] ) ) {
				return $expire;
			}
			$cap = $this->ext_ttl[ $group ][1];
			return ( $expire <= 0 || $expire > $cap ) ? $cap : $expire;
		}

		/** @param \Redis $redis Connected phpredis client. */
		private function apply_connection_options( $redis ) {
			foreach ( $this->ext_conn as $owner => $options ) {
				try {
					foreach ( $options as $name => $value ) {
						$const = 'Redis::' . self::CONNECTION_OPTIONS[ $name ];
						if ( defined( $const ) ) {
							$redis->setOption( constant( $const ), $value );
						}
					}
				} catch ( \Throwable $e ) {
					$this->ext_guard( $owner, $e, 'connection' );
				}
			}
		}

		/**
		 * Each listed extension file and what became of it this request.
		 *
		 * @return array<int,array{file:string,state:string,reason:string}>
		 */
		public function extensions() {
			$out = array();
			foreach ( $this->extensions as $file => $row ) {
				$out[] = array(
					'file'   => (string) $file,
					'state'  => $row['state'],
					'reason' => $row['reason'],
				);
			}
			return $out;
		}

		/**
		 * Keep the first file that did not load, for status in a later
		 * request. Runs at shutdown when one did not; rewritten at most once
		 * an hour while the reason stays the same.
		 */
		public function report_extensions() {
			if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
				return;
			}
			foreach ( $this->extensions as $file => $row ) {
				if ( 'loaded' === $row['state'] || 'expired' === $row['state'] ) {
					continue;
				}
				$prev = get_option( self::EXTENSION_FAILURE_OPTION );
				if ( is_array( $prev ) && ( $prev['file'] ?? '' ) === $file && ( $prev['reason'] ?? '' ) === $row['reason']
					&& (int) ( $prev['at'] ?? 0 ) > time() - 3600 ) {
					return;
				}
				update_option(
					self::EXTENSION_FAILURE_OPTION,
					array(
						'file'   => (string) $file,
						'state'  => $row['state'],
						'reason' => $row['reason'],
						'at'     => time(),
					),
					false
				);
				return;
			}
		}

		// --- What XSpeed_Object_Cache_Seam calls ----------------------------

		private function seam_fact( $name ) {
			if ( 'backend' === $name ) {
				return $this->backend;
			}
			if ( 'client' === $name ) {
				return $this->client;
			}
			return (bool) $this->persistent;
		}

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught by attach_extensions() and kept as a status reason, never printed as HTML.
		private function seam_register( $kind, $arg ) {
			$owner = $this->ext_attaching;
			if ( '' === $owner ) {
				throw new \LogicException( 'The seam accepts registrations only inside attach().' );
			}
			switch ( $kind ) {
				case 'start':
					$this->ext_start[] = array( $owner, $arg );
					return;
				case 'change':
					$this->ext_change[] = array( $owner, $arg );
					return;
				case 'command':
					$this->ext_command[] = array( $owner, $arg );
					return;
				case 'keycheck':
					$this->ext_keycheck[] = array( $owner, $arg[0], $arg[1] );
					return;
				case 'lookup':
					if ( null !== $this->ext_lookup ) {
						throw new \LogicException( 'on_lookup() is already held by ' . $this->ext_lookup[0] . '.' );
					}
					$this->ext_lookup = array( $owner, $arg );
					return;
				case 'key':
					if ( isset( $this->ext_keys[ $arg[0] ][ $arg[1] ] ) ) {
						throw new \LogicException( 'own_key() for ' . $arg[0] . ':' . $arg[1] . ' is already held by ' . $this->ext_keys[ $arg[0] ][ $arg[1] ][0] . '.' );
					}
					$this->ext_keys[ $arg[0] ][ $arg[1] ] = array( $owner, $arg[2] );
					return;
				case 'codec':
					if ( ! preg_match( '/\A[A-Za-z0-9]\z/', $arg[0] ) ) {
						throw new \InvalidArgumentException( 'A codec tag is one letter or digit.' );
					}
					if ( null !== $this->ext_codec ) {
						throw new \LogicException( 'codec() is already held by ' . $this->ext_codec[0] . '.' );
					}
					$this->ext_codec = array( $owner, $arg[0], $arg[1], $arg[2] );
					return;
				case 'lifetime':
					if ( $arg[1] < 1 ) {
						throw new \InvalidArgumentException( 'A group lifetime is at least 1 second.' );
					}
					if ( isset( $this->ext_ttl[ $arg[0] ] ) && $owner !== $this->ext_ttl[ $arg[0] ][0] ) {
						throw new \LogicException( 'group_lifetime() for ' . $arg[0] . ' is already held by ' . $this->ext_ttl[ $arg[0] ][0] . '.' );
					}
					$this->ext_ttl[ $arg[0] ] = array( $owner, $arg[1] );
					return;
				case 'topology':
					if ( null !== $this->topo_tuning ) {
						throw new \LogicException( 'topology() is already held by ' . $this->topo_tuning[0] . '.' );
					}
					$this->topo_tuning = array( $owner, self::topology_options( $arg ) );
					return;
				case 'connection':
					foreach ( $arg as $name => $value ) {
						if ( ! isset( self::CONNECTION_OPTIONS[ $name ] ) || ! is_int( $value ) ) {
							throw new \InvalidArgumentException( 'Unknown connection option: ' . self::ext_text( (string) $name ) . '.' );
						}
						$this->ext_conn[ $owner ][ $name ] = $value;
					}
					return;
			}
		}

		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

		private function seam_id( $key, $group ) {
			return $this->full_key( $key, $group );
		}

		private function seam_fetch( array $ids ) {
			if ( ! $this->persistent || null === $this->conn || empty( $ids ) ) {
				return array();
			}
			try {
				return $this->backend_get_multi( array_values( array_map( 'strval', $ids ) ) );
			} catch ( \Throwable $e ) {
				return array();
			}
		}

		private function seam_store( $id, $payload, $ttl ) {
			if ( ! $this->persistent || null === $this->conn ) {
				return false;
			}
			$ttl = $this->cap_lifetime( $ttl );
			try {
				if ( 'redis' === $this->backend ) {
					$cmd     = $ttl > 0
						? array( 'SETEX', $this->bid( $id ), (string) $ttl, $payload )
						: array( 'SET', $this->bid( $id ), $payload );
					$replies = $this->redis_write( array( $cmd ), array( $id ) );
					return is_array( $replies ) && true === $replies[0];
				}
				return (bool) $this->mc_result( $this->conn->set( $this->bid( $id ), $payload, $this->mc_expire( (int) $ttl ) ) );
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		private function seam_redis( array $commands, $read ) {
			$ids  = array();
			$cmds = array();
			foreach ( array_values( $commands ) as $cmd ) {
				$cmd  = is_array( $cmd ) ? array_values( $cmd ) : array();
				$name = isset( $cmd[0] ) && is_string( $cmd[0] ) ? strtoupper( $cmd[0] ) : '';
				$need = self::SEAM_COMMANDS[ $name ] ?? 0;
				$n    = count( $cmd );
				if ( 0 === $need || ( $need > 0 ? $n !== $need : $n < -$need ) || ( 'HMSET' === $name && 0 !== $n % 2 )
					|| ( $read && 'GET' !== $name && 'HGETALL' !== $name ) ) {
					throw new \InvalidArgumentException( 'Unsupported seam command.' );
				}
				$ids[] = (string) $cmd[1];
				$out   = array( $name, '' );
				for ( $i = 2; $i < $n; $i++ ) {
					$out[] = (string) $cmd[ $i ];
				}
				$cmds[] = $out;
			}
			if ( $read && ! $this->persistent && null !== $this->ro && 'redis' === $this->backend && ! empty( $cmds ) ) {
				return $this->readonly_seam_read( $cmds, $ids );
			}
			if ( 'redis' !== $this->backend || ! $this->persistent || null === $this->conn || empty( $cmds ) ) {
				return false;
			}
			try {
				foreach ( $cmds as $i => $unused ) {
					$cmds[ $i ][1] = $this->bid( $ids[ $i ] );
				}
				if ( ! $read ) {
					return $this->redis_write( $cmds, $ids );
				}
				for ( $attempt = 1; $attempt <= 2; ++$attempt ) {
					$cmds[]  = array( 'GET', $this->generation_key() );
					$replies = $this->redis_pipeline( $cmds );
					array_pop( $cmds );
					if ( ! is_array( $replies ) ) {
						return false;
					}
					if ( ! $this->generation_moved( array_pop( $replies ) ) ) {
						return $replies;
					}
					foreach ( $cmds as $i => $unused ) {
						$cmds[ $i ][1] = $this->bid( $ids[ $i ] );
					}
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			return false;
		}

		private function seam_encode( $value ) {
			return $this->encode( $value );
		}

		private function seam_decode( $payload ) {
			$value = $this->decode( $payload, $ok );
			return array( $ok, $value );
		}

		// --- Backend dispatch ------------------------------------------
		// Normalises method-name differences across the four client kinds:
		// phpredis + our Redis_Client (redis backend), ext/memcached + our
		// Memcached_Client (memcached backend).

		/**
		 * The string stored for a value. An int is stored as its digits, so
		 * INCRBY and Memcached's increment work on it. Everything else is
		 * serialized, strings included, so a read returns the type that was
		 * stored: maybe_serialize() passed ints, floats, booleans and null
		 * through, and Redis gave every one of them back as a string.
		 *
		 * An extension codec wraps the serialized string (never an int) and
		 * the result starts with "\0" and the codec's tag. Neither digits nor
		 * serialize() output can start with "\0", so decode() tells the two
		 * apart from the first byte.
		 *
		 * @param mixed $data Value to store.
		 * @return string
		 */
		private function encode( $data ) {
			if ( is_int( $data ) ) {
				return (string) $data;
			}
			if ( $this->igbinary ) {
				// Smaller than serialize() for arrays and objects with
				// repeated keys, as WordPress's are. (#935)
				$payload = self::IGBINARY_MARK . igbinary_serialize( $data );
			} else {
				$payload = serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Cache payload, read back by decode().
			}
			return null === $this->ext_codec ? $payload : $this->ext_encode( $payload );
		}

		/**
		 * The value of an igbinary payload (IGBINARY_MARK and igbinary's
		 * bytes), or a miss through $ok when this PHP has no igbinary or the
		 * bytes do not read. Every PHP reads both formats it can, so a
		 * changed setting, or WP-CLI beside PHP-FPM, needs no flush; a value
		 * this PHP cannot read is replaced by its next write, add() included
		 * ($unreadable).
		 *
		 * @param string $raw Stored payload.
		 * @param bool   $ok  Set to false when $raw cannot be read.
		 * @return mixed
		 */
		private function igbinary_decode( $raw, &$ok ) {
			if ( ! function_exists( 'igbinary_unserialize' ) ) {
				$ok = false;
				return false;
			}
			$value = @igbinary_unserialize( (string) substr( $raw, 1 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Bytes that do not read are a miss, not a warning on the page.
			// igbinary answers null or false for bytes it cannot read; a
			// stored null or false reads back to exactly these bytes.
			if ( ( null === $value || false === $value ) && self::IGBINARY_MARK . igbinary_serialize( $value ) !== $raw ) {
				$ok = false;
				return false;
			}
			return $value;
		}

		/**
		 * The value for a string encode() stored.
		 *
		 * A wrapped payload with no codec for its tag, because the extension
		 * is gone or failed, cannot be read: $ok comes back false and the
		 * caller treats it as a miss, so the value is rebuilt and stored
		 * again. A read from the backend notes the id in $unreadable, so an
		 * add() that finds the key taken replaces it.
		 *
		 * @param mixed $raw Stored string.
		 * @param bool  $ok  Set to false when $raw cannot be read.
		 * @return mixed
		 */
		private function decode( $raw, &$ok = null ) {
			$ok = true;
			if ( is_string( $raw ) && '' !== $raw ) {
				if ( "\0" === $raw[0] ) {
					$raw = $this->ext_decode( $raw );
					if ( false === $raw ) {
						$ok = false;
						return false;
					}
					if ( self::IGBINARY_MARK === $raw[0] ) {
						return $this->igbinary_decode( $raw, $ok );
					}
				} elseif ( self::IGBINARY_MARK === $raw[0] ) {
					return $this->igbinary_decode( $raw, $ok );
				} elseif ( (string) (int) $raw === $raw ) {
					return (int) $raw;
				} elseif ( ' ' === substr( $raw, -1 ) ) {
					// Memcached changes a number in place and pads a shorter
					// result with spaces ("0 " after 10 - 10), which read as
					// a true string. encode() serializes every string, so
					// digits and spaces only ever come from a counter. (#1026)
					$digits = rtrim( $raw, ' ' );
					if ( '' !== $digits && (string) (int) $digits === $digits ) {
						return (int) $digits;
					}
				}
			}
			return maybe_unserialize( $raw );
		}

		/**
		 * Whether this request holds the id, a stored null included, which
		 * isset() does not see.
		 */
		private function in_runtime( $id ) {
			return isset( $this->cache[ $id ] ) || array_key_exists( $id, $this->cache );
		}

		private function backend_delete( $id ) {
			if ( 'redis' === $this->backend ) {
				$replies = $this->redis_write( array( array( 'DEL', $this->bid( $id ) ) ), array( $id ) );
				return is_array( $replies ) ? $replies[0] : false;
			}
			return $this->mc_result( $this->conn->delete( $this->bid( $id ) ) );
		}

		/**
		 * Atomic add: store only when the key is absent. phpredis has no
		 * add() method, so Redis takes SET with the NX option; calling add()
		 * on phpredis threw, and the catch in add() fell through to a plain
		 * set() that overwrote whatever another process had stored.
		 */
		private function backend_add( $id, $payload, $expire ) {
			if ( 'redis' === $this->backend ) {
				$replies = $this->redis_write( array( $this->redis_set_nx_command( $this->bid( $id ), $payload, $expire ) ), array( $id ), true );
				if ( is_array( $replies ) && false === $replies[0] && $this->redis_clear_unusable( array( $id ) ) ) {
					$replies = $this->redis_write( array( $this->redis_set_nx_command( $this->bid( $id ), $payload, $expire ) ), array( $id ), true );
				}
				return is_array( $replies ) && true === $replies[0];
			}
			$added = (bool) $this->mc_result( $this->conn->add( $this->bid( $id ), $payload, $this->mc_expire( (int) $expire ) ) );
			if ( null === $this->conn ) {
				return false;
			}
			if ( ! $added && isset( $this->unreadable[ $id ] ) && ! $this->memcached_refused_add() ) {
				// Taken by a value this request could not decode: see redis_clear_unusable().
				unset( $this->unreadable[ $id ] );
				$added = (bool) $this->mc_result( $this->conn->set( $this->bid( $id ), $payload, $this->mc_expire( (int) $expire ) ) );
			}
			return $added;
		}

		/**
		 * Whether the last Memcached add() failed for a reason other than the
		 * key existing, such as a value over the item size limit. Redis never
		 * refuses SET NX for size, and an unknown client reads as "exists",
		 * the old behaviour.
		 */
		private function memcached_refused_add() {
			if ( 'memcached' !== $this->backend || null === $this->conn ) {
				return false;
			}
			if ( 'ext-memcached' === $this->client ) {
				return \Memcached::RES_NOTSTORED !== $this->conn->getResultCode();
			}
			$reply = isset( $this->conn->last_reply ) ? (string) $this->conn->last_reply : 'NOT_STORED';
			return 0 !== strpos( $reply, 'NOT_STORED' );
		}

		/**
		 * Read several ids in one round trip where the client can.
		 *
		 * @param string[] $ids     Runtime ids.
		 * @param bool     $primary True for a forced read, which no replica answers.
		 * @return array<string,mixed> Raw values keyed by runtime id; misses
		 *                             may be absent or false.
		 */
		private function backend_get_multi( array $ids, $primary = false ) {
			if ( 'redis' === $this->backend ) {
				return $this->redis_read( $ids, $primary );
			}
			$map = array();
			foreach ( $ids as $id ) {
				$map[ $this->bid( $id ) ] = $id;
			}
			if ( 'ext-memcached' === $this->client ) {
				$vals = $this->mc_result( $this->conn->getMulti( array_keys( $map ) ) );
			} elseif ( 'builtin-memcached' === $this->client && method_exists( $this->conn, 'get_multi' ) ) {
				$vals = $this->mc_result( $this->conn->get_multi( array_keys( $map ) ) );
			} else {
				$vals = array();
				foreach ( $map as $bid => $unused ) {
					$vals[ $bid ] = $this->conn->get( $bid );
				}
			}
			$out = array();
			foreach ( is_array( $vals ) ? $vals : array() as $bid => $value ) {
				if ( isset( $map[ $bid ] ) ) {
					$out[ $map[ $bid ] ] = $value;
				}
			}
			return $out;
		}

		/**
		 * Store several payloads, batched where the client can.
		 *
		 * @param array<string,string> $payloads Serialized values keyed by runtime id.
		 * @param int                  $expire   TTL in seconds, 0 for none.
		 * @return string[] Runtime ids the backend did not store.
		 */
		private function backend_set_multi( array $payloads, $expire ) {
			$failed = array();

			if ( 'redis' === $this->backend ) {
				$commands = array();
				foreach ( $payloads as $id => $payload ) {
					$commands[] = $expire > 0
						? array( 'SETEX', $this->bid( $id ), (string) $expire, $payload )
						: array( 'SET', $this->bid( $id ), $payload );
				}
				$replies = $this->redis_write( $commands, array_keys( $payloads ) );
				$i       = 0;
				foreach ( $payloads as $id => $unused ) {
					if ( ! is_array( $replies ) || true !== $replies[ $i ] ) {
						$failed[] = $id;
					}
					++$i;
				}
				return $failed;
			}

			$map = array();
			foreach ( $payloads as $id => $payload ) {
				$map[ $this->bid( $id ) ] = $id;
			}
			if ( 'ext-memcached' === $this->client && $this->mc_result( $this->conn->setMulti( array_combine( array_keys( $map ), array_values( $payloads ) ), $this->mc_expire( (int) $expire ) ) ) ) {
				return array();
			}
			if ( null === $this->conn ) {
				return array_keys( $payloads );
			}

			// No batch primitive, or setMulti refused something (an item over
			// the size limit fails the whole call): store one by one to learn
			// which keys did not make it.
			return $this->backend_set_individual( $payloads, $expire );
		}

		/** Isolate payload errors so one refused value cannot erase its neighbors. */
		private function backend_set_individual( array $payloads, $expire ) {
			$failed = array();
			$disconnected = false;
			foreach ( $payloads as $id => $payload ) {
				if ( $disconnected ) {
					$failed[] = $id;
					continue;
				}
				try {
					if ( 'redis' === $this->backend ) {
						$cmd = $expire > 0
							? array( 'SETEX', $this->bid( $id ), (string) $expire, $payload )
							: array( 'SET', $this->bid( $id ), $payload );
						$replies = $this->redis_write( array( $cmd ), array( $id ) );
						$ok = is_array( $replies ) && true === $replies[0];
						$disconnected = false === $replies;
					} else {
						$ok           = $this->mc_result( $this->conn->set( $this->bid( $id ), $payload, $this->mc_expire( (int) $expire ) ) );
						$disconnected = null === $this->conn;
					}
				} catch ( \Throwable $e ) {
					$ok = false;
					// Only payload errors leave the connection safe to retry.
					$disconnected = ! $e instanceof \TypeError && ! $e instanceof \ValueError;
				}
				if ( ! $ok ) {
					$failed[] = $id;
				}
			}
			return $failed;
		}

		/**
		 * SET NX for several ids in one Redis round trip.
		 *
		 * @param array<string,string> $payloads Serialized values keyed by runtime id.
		 * @param int                  $expire   TTL in seconds, 0 for none.
		 * @return array<string,bool|null>|null Per runtime id: true stored,
		 *                                      false already present, null
		 *                                      refused. Null when the
		 *                                      pipeline failed.
		 */
		private function redis_add_multi( array $payloads, $expire, $retry = true ) {
			$commands = array();
			foreach ( $payloads as $id => $payload ) {
				$commands[] = $this->redis_set_nx_command( $this->bid( $id ), $payload, $expire );
			}
			$replies = $this->redis_write( $commands, array_keys( $payloads ), true );
			if ( ! is_array( $replies ) ) {
				return null;
			}
			$stored = array();
			$taken  = array();
			$i      = 0;
			foreach ( $payloads as $id => $unused ) {
				$stored[ $id ] = null === $replies[ $i ] ? null : true === $replies[ $i ];
				if ( false === $stored[ $id ] ) {
					$taken[] = $id;
				}
				++$i;
			}
			if ( $retry && $taken ) {
				$cleared = $this->redis_clear_unusable( $taken );
				if ( $cleared ) {
					$again = $this->redis_add_multi( array_intersect_key( $payloads, array_flip( $cleared ) ), $expire, false );
					foreach ( is_array( $again ) ? $again : array() as $id => $ok ) {
						$stored[ $id ] = $ok;
					}
				}
			}
			return $stored;
		}

		/**
		 * Delete the ids among $ids whose Redis key holds a value this
		 * request cannot use, after a SET NX found them taken: a type other
		 * than a string, or a wrapped payload this request read and could
		 * not decode.
		 *
		 * Both read as a miss, so every page read the database and offered
		 * the value to a SET NX that never took it, until the key expired or
		 * a flush. A type other than a string is left by an extension that
		 * has gone (a hash, say): MGET reads it as nil. A wrapped payload
		 * with no codec for its tag is left by an extension that has gone or
		 * that changed its format, or by a request whose PHP has another
		 * compressor (WP-CLI beside PHP-FPM); one such store spent 921 Redis
		 * commands on a product page instead of 12. The read already proved
		 * the second case, so those ids are deleted with no TYPE; the others
		 * cost one TYPE each, on an add that found its key taken, which is
		 * rare: an add follows a miss.
		 *
		 * @param string[] $ids Runtime ids.
		 * @return string[]|false Ids deleted, false when there were none.
		 */
		private function redis_clear_unusable( array $ids ) {
			$other = array();
			$ask   = array();
			foreach ( $ids as $id ) {
				if ( isset( $this->unreadable[ $id ] ) ) {
					$other[] = $id;
				} else {
					$ask[] = $id;
				}
			}
			if ( $ask ) {
				$commands = array();
				foreach ( $ask as $id ) {
					$commands[] = array( 'TYPE', $this->bid( $id ) );
				}
				try {
					$types = $this->redis_pipeline( $commands );
				} catch ( \Throwable $e ) {
					$types = false;
				}
				foreach ( is_array( $types ) ? $types : array() as $i => $type ) {
					if ( 'string' !== $type && 'none' !== $type && isset( $ask[ $i ] ) ) {
						$other[] = $ask[ $i ];
					}
				}
			}
			if ( ! $other || ! is_array( $this->redis_delete_multi( $other ) ) ) {
				return false;
			}
			foreach ( $other as $id ) {
				unset( $this->unreadable[ $id ] );
			}
			return $other;
		}

		/**
		 * Delete a key an own_key() store holds: its own id and its plain
		 * id, in one round trip on Redis.
		 *
		 * @return bool True when either was there.
		 */
		private function delete_owned( $id, $own_id ) {
			if ( 'redis' !== $this->backend ) {
				$a = (bool) $this->backend_delete( $own_id );
				return (bool) $this->backend_delete( $id ) || $a;
			}
			$replies = $this->redis_delete_multi( array( $own_id, $id ) );
			return is_array( $replies ) && ( (int) $replies[0] + (int) $replies[1] ) > 0;
		}

		/**
		 * DEL several ids in one Redis round trip, one reply per id.
		 *
		 * @param string[] $ids Runtime ids.
		 * @return array|false Per-id delete counts, or false on failure.
		 */
		private function redis_delete_multi( array $ids ) {
			$commands = array();
			foreach ( $ids as $id ) {
				$commands[] = array( 'DEL', $this->bid( $id ) );
			}
			return $this->redis_write( $commands, $ids );
		}

		/**
		 * Pass a Memcached reply through, and stop using the server for the
		 * rest of the page when the command timed out or lost the connection.
		 *
		 * Redis trips the breaker on its first timeout; Memcached did not, so
		 * every later command waited its own timeout (about 40 seconds a page
		 * with the bundled client, 200 with the extension) and the bundled
		 * client could read one command's late reply as the next one's.
		 *
		 * @param mixed $result The client's answer.
		 * @return mixed The same answer.
		 */
		private function mc_result( $result ) {
			if ( false !== $result || 'memcached' !== $this->backend || null === $this->conn ) {
				return $result;
			}
			if ( 'builtin-memcached' === $this->client ) {
				$down = method_exists( $this->conn, 'connected' ) && ! $this->conn->connected();
			} else {
				$down = in_array( (int) $this->conn->getResultCode(), self::mc_down_codes(), true );
			}
			if ( $down ) {
				$this->fail( 'timeout' );
			}
			return $result;
		}

		/**
		 * The extension's poll, send and receive timeout in milliseconds.
		 * 0 or less means the default, as on Redis. Below 100 ms a busy
		 * server's ordinary reply already counts as a timeout: a constant of
		 * 0 became 1 ms and switched the cache off for most pages (R4).
		 *
		 * @param float $seconds The read timeout setting.
		 * @return int
		 */
		public static function mc_read_ms( $seconds ) {
			return $seconds <= 0 ? 1000 : (int) max( 100, $seconds * 1000 );
		}

		/** @return int[] ext/memcached result codes that mean the server is not answering. */
		private static function mc_down_codes() {
			$codes = array();
			foreach ( array( 'RES_TIMEOUT', 'RES_CONNECTION_FAILURE', 'RES_WRITE_FAILURE', 'RES_READ_FAILURE', 'RES_UNKNOWN_READ_FAILURE', 'RES_ERRNO', 'RES_SERVER_MARKED_DEAD', 'RES_SERVER_TEMPORARILY_DISABLED', 'RES_NO_SERVERS', 'RES_HOST_LOOKUP_FAILURE' ) as $name ) {
				if ( defined( 'Memcached::' . $name ) ) {
					$codes[] = (int) constant( 'Memcached::' . $name );
				}
			}
			return $codes;
		}

		/**
		 * The expiry Memcached is sent. Memcached reads a number over 30 days
		 * as a unix timestamp, so a year-long transient was stored as already
		 * expired: the write said true and the value was gone.
		 *
		 * @param int $expire TTL in seconds, 0 for none.
		 * @return int
		 */
		private function mc_expire( $expire ) {
			return $expire > 2592000 ? time() + $expire : $expire;
		}

		private function backend_incr( $id, $offset ) {
			if ( 'redis' === $this->backend ) {
				$replies = $this->redis_write( array( array( 'INCRBY', $this->bid( $id ), (string) $offset ) ), array( $id ), true );
				return is_array( $replies ) ? $replies[0] : false;
			}
			return $this->mc_result(
				'builtin-memcached' === $this->client
					? $this->conn->incr( $this->bid( $id ), $offset )
					: $this->conn->increment( $this->bid( $id ), $offset )
			);
		}

		private function backend_decr( $id, $offset ) {
			if ( 'redis' === $this->backend ) {
				$replies = $this->redis_write( array( array( 'DECRBY', $this->bid( $id ), (string) $offset ) ), array( $id ), true );
				return is_array( $replies ) ? $replies[0] : false;
			}
			return $this->mc_result(
				'builtin-memcached' === $this->client
					? $this->conn->decr( $this->bid( $id ), $offset )
					: $this->conn->decrement( $this->bid( $id ), $offset )
			);
		}

		// --- Redis generation checks -----------------------------------
		// A Redis flush only moves the generation counter (#801), so a
		// request that resolved its generation before another request
		// flushed would keep reading and writing the dead one. Every read
		// and write therefore carries a read of the counter in the same
		// round trip, and the request follows the counter when it moved.

		/**
		 * Read ids with one MGET that also fetches the generation counter.
		 * When the counter moved, the request adopts it and reads again
		 * from the new generation.
		 *
		 * @param string[] $ids     Runtime ids.
		 * @param bool     $primary True to skip the replicas: a forced read
		 *                          wants the value as it is now, and a
		 *                          replica may still lag a write. (#1025)
		 * @return array<string,mixed> Raw values keyed by runtime id.
		 */
		private function redis_read( array $ids, $primary = false ) {
			// A forced read wants the value as it is now, not a deferred miss.
			if ( ! $primary && null === $this->generation && $this->defer_generation() ) {
				return array();
			}
			$ids  = array_values( $ids );
			$vals = $this->redis_mget( $ids, true, $primary );
			if ( ! is_array( $vals ) ) {
				return array();
			}
			$counter = array_splice( $vals, -2 );
			if ( $this->generation_moved( $counter ) ) {
				$vals = $this->redis_mget( $ids, false, $primary );
				if ( ! is_array( $vals ) ) {
					return array();
				}
			}
			return array_combine( $ids, $vals );
		}

		/**
		 * MGET the backend keys for $ids, optionally followed by the counter.
		 *
		 * @return array|false Values in order, false on failure.
		 */
		private function redis_mget( array $ids, $with_counter, $primary = false ) {
			if ( null === $this->conn ) {
				return false;
			}
			$keys = array();
			foreach ( $ids as $id ) {
				$keys[] = $this->bid( $id );
			}
			if ( $with_counter ) {
				// Both counters: a drop-in from before #1181 still running
				// against this Redis flushes only the old one ($long_mode).
				$keys = array_merge( $keys, $this->counter_keys() );
			}
			if ( null !== $this->replica_nodes && ! $this->wrote && ! $primary ) {
				$timed = microtime( true );
				$vals  = $this->replica_mget( $keys );
				if ( false !== $vals ) {
					$this->backend_time += microtime( true ) - $timed;
					++$this->backend_calls;
					++$this->backend_commands;
					if ( $this->backoff_pending ) {
						$this->backoff_clear();
					}
					return $vals;
				}
			}
			$start = null === $this->ext_command ? 0 : hrtime( true );
			$timed = microtime( true );
			try {
				if ( method_exists( $this->conn, 'mget' ) ) {
					$vals = $this->conn->mget( $keys );
					++$this->backend_commands;
				} else {
					$vals = array();
					foreach ( $keys as $key ) {
						$vals[] = $this->conn->get( $key );
					}
					$this->backend_commands += count( $keys );
				}
			} catch ( \Throwable $e ) {
				if ( 0 !== $start ) {
					$this->ext_command_event( array( array_merge( array( 'MGET' ), $keys ) ), $start, false );
				}
				$this->redis_failed( $e, false );
				return false;
			}
			$this->backend_time += microtime( true ) - $timed;
			++$this->backend_calls;
			if ( 0 !== $start ) {
				$this->ext_command_event( array( array_merge( array( 'MGET' ), $keys ) ), $start, is_array( $vals ) );
			}
			if ( $this->builtin_dropped() ) {
				$this->fail( 'timeout' );
				return false;
			}
			if ( ! is_array( $vals ) || count( $vals ) !== count( $keys ) ) {
				if ( '' !== $this->topo_id && method_exists( $this->conn, 'getLastError' ) ) {
					$this->topology_error( (string) $this->conn->getLastError() );
				}
				return false;
			}
			if ( $this->backoff_pending ) {
				$this->backoff_clear();
			}
			return array_values( $vals );
		}

		/**
		 * Run Redis write commands in one round trip, followed by a read of
		 * the generation counter.
		 *
		 * When the counter shows that another request flushed after this one
		 * resolved its generation, the commands wrote to the dead generation.
		 *
		 * A plain write (SET, DEL) is not repeated in the new generation: this
		 * request's value may come from a read made before the flush, and a
		 * third request may already have cached an older database value
		 * there. Those keys are deleted in the new generation instead, so the
		 * next read goes to the database.
		 *
		 * An atomic write (SET NX, INCRBY, DECRBY) is run again in the new
		 * generation and its replies replace the dead generation's. Deleting
		 * there would drop a lock or counter another request holds, and the
		 * dead generation's SET NX reply would report a lock nobody can see.
		 * Atomic commands must be one per id, in the order of $ids.
		 *
		 * @param array    $commands Commands as array( NAME, key, ...args ).
		 * @param string[] $ids      Runtime ids the commands touch.
		 * @param bool     $atomic   True for SET NX, INCRBY and DECRBY.
		 * @return array|false Normalised replies, one per command, or false
		 *                     when the round trip failed.
		 */
		private function redis_write( array $commands, array $ids, $atomic = false ) {
			$ids = array_values( $ids );
			for ( $attempt = 1; ; ++$attempt ) {
				$commands[] = array( 'GET', $this->generation_key() );
				$replies    = $this->redis_pipeline( $commands );
				array_pop( $commands );
				if ( ! is_array( $replies ) ) {
					return false;
				}
				$counter = array_pop( $replies );
				if ( empty( $ids ) || ! $this->generation_moved( $counter ) ) {
					return $replies;
				}
				if ( ! $atomic ) {
					$deletes = array();
					foreach ( $ids as $id ) {
						$deletes[] = array( 'DEL', $this->bid( $id ) );
					}
					try {
						$deleted = $this->redis_pipeline( $deletes );
					} catch ( \Throwable $e ) {
						// A fallback write would revive values read before the flush.
						return false;
					}
					if ( ! is_array( $deleted ) || count( $deleted ) !== count( $ids ) ) {
						return false;
					}
					foreach ( $deleted as $result ) {
						if ( ! is_int( $result ) || $result < 0 ) {
							return false;
						}
					}
					return $replies;
				}
				if ( $attempt >= 3 ) {
					// Flushes keep landing between attempts: report nothing
					// stored rather than a result from a dead generation.
					return array_fill( 0, count( $replies ), false );
				}
				foreach ( $commands as $i => $cmd ) {
					$commands[ $i ][1] = $this->bid( $ids[ $i ] );
				}
			}
		}

		/**
		 * Follow a counter value read from Redis.
		 *
		 * @param mixed $value Counter reply.
		 * @return bool True when the generation changed.
		 */
		private function adopt_generation( $value, $long = null ) {
			$long = null === $long ? $this->long_mode : (bool) $long;
			if ( ! $this->is_generation_value( $value ) || ( (int) $value === $this->generation && $long === $this->long_mode ) ) {
				return false;
			}
			$this->set_generation( (int) $value, $long );
			$this->generation_private = false;
			if ( null !== $this->ext_change ) {
				$this->ext_changed( null );
			}
			return true;
		}

		/**
		 * Check a counter reply fetched beside a read or write, and switch to
		 * the counter's generation when it differs from this request's.
		 *
		 * A missing counter (evicted, or deleted by a disable) proves
		 * nothing: another request may have flushed before it went, and the
		 * retired generation's values stay in Redis until the reclaim. So the
		 * request resolves the counter again, which seeds a new one above
		 * every earlier generation. When Redis would not store this request's
		 * seed, the generation is already one nobody else writes to and
		 * there is nothing to check.
		 *
		 * @param mixed $value Counter reply.
		 * @return bool True when the generation changed.
		 */
		private function generation_moved( $value ) {
			if ( is_array( $value ) ) {
				// Both counters, read together (counter_keys()).
				$reading = $this->counter_reading( $value );
				if ( null !== $reading ) {
					$this->retire_short_counter( $value );
					return $this->adopt_generation( $reading[1], $reading[0] );
				}
			} elseif ( $this->is_generation_value( $value ) ) {
				return $this->adopt_generation( $value );
			}
			if ( $this->generation_private ) {
				return false;
			}
			$was_gen  = $this->generation;
			$was_long = $this->long_mode;
			$fresh    = $this->resolve_redis_generation();
			if ( $fresh === $was_gen && $this->long_mode === $was_long ) {
				return false;
			}
			$this->set_generation( $fresh, $this->long_mode );
			if ( null !== $this->ext_change ) {
				$this->ext_changed( null );
			}
			return true;
		}

		/**
		 * Read the counter now and follow it, for an operation that must act
		 * on the current generation rather than the one this request saw
		 * first.
		 *
		 * @return int The current generation.
		 */
		private function refresh_generation() {
			$gen = $this->generation();
			if ( 'redis' === $this->backend ) {
				$counters = $this->redis_mget( array(), true, true );
				if ( null !== $this->conn && is_array( $counters ) ) {
					$this->generation_moved( $counters );
				}
			}
			return null === $this->generation ? $gen : $this->generation;
		}

		/** @param mixed $value */
		private function is_generation_value( $value ) {
			return ( is_int( $value ) && $value > 0 ) || ( is_string( $value ) && '' !== $value && ctype_digit( $value ) && (int) $value > 0 );
		}

		/** SET NX command, with a TTL when $expire is positive. */
		private function redis_set_nx_command( $key, $payload, $expire ) {
			$cmd = array( 'SET', $key, $payload, 'NX' );
			if ( $expire > 0 ) {
				$cmd[] = 'EX';
				$cmd[] = (string) (int) $expire;
			}
			return $cmd;
		}

		/**
		 * Send commands to Redis in one round trip on either client and
		 * normalise the replies: true/false for SET and SETEX, an int (or
		 * false on an error reply) for DEL, INCRBY and DECRBY, and the value
		 * or false for GET.
		 *
		 * @param array $commands Commands as array( NAME, key, ...args ).
		 * @return array|false Replies in order, or false when the round trip failed.
		 */
		private function redis_pipeline( array $commands ) {
			if ( null === $this->ext_command ) {
				return $this->redis_pipeline_run( $commands );
			}
			$start = hrtime( true );
			$out   = false;
			try {
				$out = $this->redis_pipeline_run( $commands );
				return $out;
			} finally {
				$this->ext_command_event( array_values( $commands ), $start, false !== $out );
			}
		}

		/** redis_pipeline() without the command event. */
		private function redis_pipeline_run( array $commands ) {
			if ( null === $this->conn ) {
				return false;
			}
			$commands = array_values( $commands );
			$start    = microtime( true );
			if ( null !== $this->replica_nodes && ! $this->wrote && $this->has_write( $commands ) ) {
				$this->wrote = true;
			}
			try {
				if ( 'phpredis' === $this->client ) {
					$pipe = $this->conn->multi( \Redis::PIPELINE );
					foreach ( $commands as $cmd ) {
						$this->phpredis_queue( $pipe, $cmd );
					}
					$raw = $pipe->exec();
				} elseif ( 'relay' === $this->client ) {
					$pipe = $this->conn->pipeline();
					foreach ( $commands as $cmd ) {
						$this->phpredis_queue( $pipe, $cmd );
					}
					$raw = $pipe->exec();
				} elseif ( method_exists( $this->conn, 'pipeline' ) ) {
					$raw = $this->conn->pipeline( $commands );
				} else {
					$raw = array();
					foreach ( $commands as $cmd ) {
						$raw[] = $this->redis_single( $cmd );
					}
				}
			} catch ( \TypeError | \ValueError $e ) {
				// A payload the client cannot send: the connection is fine,
				// and the caller retries the batch one key at a time.
				throw $e;
			} catch ( \Throwable $e ) {
				// phpredis throws for an error reply inside a pipeline as
				// well as for a timeout; the open socket tells them apart.
				$this->redis_failed( $e, $this->has_write( $commands ), $commands );
				return false;
			}
			if ( $this->builtin_dropped() ) {
				$this->fail( 'timeout' );
				return false;
			}
			$this->backend_time += microtime( true ) - $start;
			++$this->backend_calls;
			$this->backend_commands += count( $commands );
			if ( ! is_array( $raw ) || count( $raw ) !== count( $commands ) ) {
				return false;
			}
			if ( $this->backoff_pending ) {
				$this->backoff_clear();
			}
			$out     = array();
			$refused = array();
			foreach ( $commands as $i => $cmd ) {
				$r   = $raw[ $i ];
				$bad = false === $r && $this->false_is_refusal( $cmd );
				if ( $bad ) {
					$refused[] = $cmd;
				}
				switch ( $cmd[0] ) {
					case 'SET':
					case 'SETEX':
						// A refusal is reported as null so a caller can keep
						// that value for the request. A SET NX that found the
						// key answers null on the bundled client and false on
						// phpredis, and stays "not set". (#977)
						if ( $bad ) {
							$out[] = null;
							break;
						}
						$out[] = true === $r || 'OK' === $r || '+OK' === $r;
						break;
					case 'GET':
						$out[] = null === $r ? false : $r;
						break;
					case 'HMSET':
						$out[] = true === $r || 'OK' === $r || '+OK' === $r;
						break;
					case 'HGETALL':
						$out[] = $this->hash_reply( $r );
						break;
					case 'TYPE':
						$out[] = $this->type_reply( $r );
						break;
					default:
						$out[] = is_int( $r ) || ( is_string( $r ) && is_numeric( $r ) ) ? (int) $r : false;
				}
			}
			if ( $refused ) {
				$this->note_refusal( $this->client_error(), $refused );
			}
			return $out;
		}

		/**
		 * Whether a false reply to $cmd means Redis answered with an error.
		 * phpredis throws for OOM, READONLY and NOPERM but answers false for
		 * others, such as WRONGTYPE on HMSET, so every write is checked on
		 * every client: a refused options hash write used to read as stored.
		 * Only runs on a false reply, never on the success path.
		 *
		 * @param array $cmd Command as array( NAME, key, ...args ).
		 * @return bool
		 */
		private function false_is_refusal( array $cmd ) {
			switch ( $cmd[0] ) {
				case 'GET':
				case 'HGETALL':
				case 'TYPE':
					return false;
				case 'SET':
					// phpredis answers false to a SET NX that found the key.
					return 'builtin' === $this->client || ! isset( $cmd[3] );
				case 'EXPIRE':
					// phpredis answers false for a key that is not there.
					return 'builtin' === $this->client || '' !== $this->client_error( false );
				default:
					return true;
			}
		}

		/**
		 * The client's last error reply. phpredis keeps its last error until
		 * cleared, so $take clears it, and a later reply is not blamed on it.
		 * A refusal the client kept no message for reads as 'ERR'.
		 *
		 * @param bool $take True to report the refusal.
		 * @return string
		 */
		private function client_error( $take = true ) {
			if ( 'builtin' === $this->client ) {
				$message = $this->builtin_error();
			} else {
				$message = method_exists( $this->conn, 'getLastError' ) ? (string) $this->conn->getLastError() : '';
				if ( $take && '' !== $message && method_exists( $this->conn, 'clearLastError' ) ) {
					$this->conn->clearLastError();
				}
			}
			return $take && '' === $message ? 'ERR' : $message;
		}

		/** The bundled client closed its socket during the last call: a timeout or a cut-off reply. */
		private function builtin_dropped() {
			return 'builtin' === $this->client && method_exists( $this->conn, 'is_connected' ) && ! $this->conn->is_connected();
		}

		/** The bundled client's last error reply, or ''. */
		private function builtin_error() {
			return 'builtin' === $this->client && method_exists( $this->conn, 'last_error' ) ? (string) $this->conn->last_error() : '';
		}

		/** Whether a batch carries a command that writes. */
		private function has_write( array $commands ) {
			foreach ( $commands as $cmd ) {
				if ( 'GET' !== $cmd[0] && 'HGETALL' !== $cmd[0] && 'TYPE' !== $cmd[0] ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Field => value map from an HGETALL reply: phpredis gives the map,
		 * the bundled client field, value, field, value. False for an error
		 * reply, such as a key of another type.
		 *
		 * @param mixed $r Reply.
		 * @return array<string,string>|false
		 */
		private function hash_reply( $r ) {
			if ( ! is_array( $r ) ) {
				return false;
			}
			if ( $this->ext_client() ) {
				return $r;
			}
			$map = array();
			for ( $i = 0, $n = count( $r ); $i + 1 < $n; $i += 2 ) {
				$map[ (string) $r[ $i ] ] = $r[ $i + 1 ];
			}
			return $map;
		}

		/**
		 * A TYPE reply as Redis names it: phpredis gives an int constant,
		 * the bundled client the name. 'string' when unknown, so nothing is
		 * deleted on a reply this cache cannot read.
		 *
		 * @param mixed $r Reply.
		 * @return string
		 */
		private function type_reply( $r ) {
			if ( is_int( $r ) && 'phpredis' === $this->client && class_exists( 'Redis', false ) ) {
				if ( \Redis::REDIS_NOT_FOUND === $r ) {
					return 'none';
				}
				return \Redis::REDIS_STRING === $r ? 'string' : 'other';
			}
			if ( is_int( $r ) && 'relay' === $this->client && defined( 'Relay\\Relay::REDIS_STRING' ) ) {
				if ( constant( 'Relay\\Relay::REDIS_NOT_FOUND' ) === $r ) {
					return 'none';
				}
				return constant( 'Relay\\Relay::REDIS_STRING' ) === $r ? 'string' : 'other';
			}
			return is_string( $r ) && '' !== $r ? strtolower( ltrim( $r, '+' ) ) : 'string';
		}

		/** Queue one command on a phpredis pipeline. */
		private function phpredis_queue( $pipe, array $cmd ) {
			switch ( $cmd[0] ) {
				case 'SET':
					if ( isset( $cmd[3] ) ) {
						$opts = isset( $cmd[5] ) ? array( 'nx', 'ex' => (int) $cmd[5] ) : array( 'nx' );
						$pipe->set( $cmd[1], $cmd[2], $opts );
					} else {
						$pipe->set( $cmd[1], $cmd[2] );
					}
					break;
				case 'SETEX':
					$pipe->setex( $cmd[1], (int) $cmd[2], $cmd[3] );
					break;
				case 'DEL':
					$pipe->del( $cmd[1] );
					break;
				case 'INCRBY':
					$pipe->incrBy( $cmd[1], (int) $cmd[2] );
					break;
				case 'DECRBY':
					$pipe->decrBy( $cmd[1], (int) $cmd[2] );
					break;
				case 'HGETALL':
					$pipe->hGetAll( $cmd[1] );
					break;
				case 'HMSET':
					$map = array();
					for ( $i = 2, $n = count( $cmd ); $i + 1 < $n; $i += 2 ) {
						$map[ (string) $cmd[ $i ] ] = $cmd[ $i + 1 ];
					}
					$pipe->hMSet( $cmd[1], $map );
					break;
				case 'HDEL':
					$pipe->hDel( $cmd[1], ...array_slice( $cmd, 2 ) );
					break;
				case 'EXPIRE':
					$pipe->expire( $cmd[1], (int) $cmd[2] );
					break;
				case 'TYPE':
					$pipe->type( $cmd[1] );
					break;
				default:
					$pipe->get( $cmd[1] );
			}
		}

		/**
		 * Run one command, tripping the breaker when the connection fails.
		 *
		 * @return mixed The reply, or false.
		 */
		private function redis_command( array $cmd ) {
			if ( null === $this->conn ) {
				return false;
			}
			if ( 'GET' !== $cmd[0] ) {
				$this->wrote = true;
			}
			$start = null === $this->ext_command ? 0 : hrtime( true );
			try {
				$r = $this->redis_single( $cmd );
			} catch ( \TypeError | \ValueError $e ) {
				throw $e;
			} catch ( \Throwable $e ) {
				if ( 0 !== $start ) {
					$this->ext_command_event( array( $cmd ), $start, false );
				}
				$this->redis_failed( $e, 'GET' !== $cmd[0], array( $cmd ) );
				return false;
			}
			if ( 0 !== $start ) {
				$this->ext_command_event( array( $cmd ), $start, true );
			}
			if ( $this->builtin_dropped() ) {
				$this->fail( 'timeout' );
				return false;
			}
			if ( false === $r && $this->false_is_refusal( $cmd ) ) {
				$this->note_refusal( $this->client_error(), array( $cmd ) );
			}
			return $r;
		}

		/** Run one command on a client that cannot pipeline. */
		private function redis_single( array $cmd ) {
			switch ( $cmd[0] ) {
				case 'SET':
					return isset( $cmd[3] )
						? $this->conn->add( $cmd[1], $cmd[2], isset( $cmd[5] ) ? (int) $cmd[5] : 0 )
						: $this->conn->set( $cmd[1], $cmd[2] );
				case 'SETEX':
					return $this->conn->setex( $cmd[1], (int) $cmd[2], $cmd[3] );
				case 'DEL':
					return $this->conn->del( $cmd[1] );
				case 'INCRBY':
					return $this->conn->incrBy( $cmd[1], (int) $cmd[2] );
				case 'DECRBY':
					return $this->conn->decrBy( $cmd[1], (int) $cmd[2] );
				case 'TYPE':
					return method_exists( $this->conn, 'type' ) ? $this->conn->type( $cmd[1] ) : 'string';
				default:
					return $this->conn->get( $cmd[1] );
			}
		}

		/**
		 * Flush persistent values.
		 *
		 * Redis advances the generation counter, so every key of the old
		 * generation becomes unreachable in one command and a cron event
		 * deletes them later (#801). Memcached advances its own counter the
		 * same way and lets LRU drop the old keys.
		 *
		 * @return bool False when the flush could not be carried out.
		 */
		private function backend_flush() {
			if ( 'redis' === $this->backend ) {
				// An empty salt cannot limit the flush to this site. (FBS-83119)
				if ( '' === $this->salt ) {
					return false;
				}
				return $this->redis_flush();
			}

			// Memcached cannot enumerate keys. Advance this site's namespace
			// so its values become unreachable without a server-wide flush.
			return $this->bump_generation();
		}

		/**
		 * Advance the Redis generation counter.
		 *
		 * INCRBY keeps concurrent flushes from overwriting each other. When
		 * the counter came back at or below this request's generation, it was
		 * evicted and recreated, so it is raised past both this request's
		 * generation and the time-based seed. When Redis refuses the
		 * increment (out of memory under noeviction, NOPERM, an error), the
		 * flush deletes this site's keys instead and reports whether that
		 * worked.
		 *
		 * @return bool
		 */
		private function redis_flush() {
			// Both counters first: while the old one exists, a drop-in from
			// before #1181 may be reading it, and only moving that one
			// reaches it ($long_mode).
			$current = $this->refresh_generation();
			$key     = $this->generation_key();
			$new     = $this->redis_incr( $key, 1 );

			if ( $this->long_mode && false !== $new && $new <= $current ) {
				// The old counter was gone, so no request still follows it
				// (a drop-in from before #1181 seeds it from the clock, far
				// above). Take back the one this increment created and flush
				// the short keys instead.
				$this->redis_command( array( 'DEL', $key ) );
				$this->long_mode  = false;
				$this->generation = null;
				return $this->redis_flush();
			}

			if ( false !== $new && $new <= $current ) {
				$target = max( $current + 1, $this->generation_seed() );
				$new    = $this->redis_incr( $key, $target - $new );
				if ( false === $new || $new <= $current ) {
					// A counter that cannot be moved past this generation
					// would hand other requests a generation that is still
					// live. Remove it; the next reader seeds a fresh one.
					try {
						$this->conn->del( $key );
					} catch ( \Throwable $e ) {
						unset( $e );
					}
					$new = false;
				}
			}

			if ( false === $new ) {
				return $this->redis_flush_by_delete();
			}

			$this->set_generation( $new, $this->long_mode );
			$this->generation_private = false;
			$this->persist_generation_floor( $new );
			$this->queue_reclaim();
			return true;
		}

		/**
		 * Delete every key this site owns in every generation, for when the
		 * counter cannot be moved. Covers the current `{salt}:{G}{blog}.`
		 * shape, the `{salt}:g{n}:{blog}:` shape before #1181, the flat
		 * `{salt}:{blog}:` shape of 1.4.4 and earlier, and the `{salt}|g{n}:`
		 * keys and `{salt}.xspeed-oc-gen` counter of the build QA tested
		 * before #813. The counters themselves are kept, so the generation in
		 * use stays: every short key goes whatever its name (in long mode,
		 * every long key too), and a neighbouring salt that starts with such
		 * a head (`{salt}:B.shop`) gets a miss, never a wrong value. The
		 * shapes no request reads any more keep NEIGHBOUR, so a salt such as
		 * `{salt}:3` or `{salt}:g5:3` keeps its keys (#1182).
		 *
		 * @return bool True only when every matching key was deleted.
		 */
		private function redis_flush_by_delete() {
			// The old salt's keys too (see $lsalt): a drop-in from before
			// #1181 may still read them.
			foreach ( array_unique( array( $this->salt, $this->long_salt() ) ) as $salt ) {
				$quoted = preg_quote( $salt, '/' );
				$long   = $this->long_mode ? '' : self::NEIGHBOUR;
				if ( -1 === $this->delete_redis_pattern(
					$this->escape_glob( $salt ) . '*',
					'/\A' . $quoted . '(?::[A-Z]+(?:[1-9][0-9]*)?\.|:g[0-9]+:[0-9]+:' . $long . '|:[0-9]+:' . self::NEIGHBOUR . '|\|g[0-9]+:[0-9]+:|\.xspeed-oc-gen\z)/'
				) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * INCRBY on the connected Redis client.
		 *
		 * @return int|false The new value, or false when Redis refused.
		 */
		private function redis_incr( $key, $by ) {
			$new = $this->redis_command( array( 'INCRBY', $key, (string) (int) $by ) );
			return is_int( $new ) || ( is_string( $new ) && is_numeric( $new ) ) ? (int) $new : false;
		}

		/**
		 * Value for a new Redis counter: one past the database floor, which
		 * every flush raises to the generation it moved to, and one past the
		 * generation this request was on, if any. So a counter Redis evicted
		 * comes back above every generation a flush retired and above what
		 * this request may have read, and the generations stay small enough
		 * to cost one or two letters a key (#1181). Up to #1181 it was also
		 * never below the current time in milliseconds, which made every key
		 * 13 bytes longer.
		 *
		 * @return int
		 */
		private function generation_seed() {
			return max( $this->generation_floor(), $this->short_gen, $this->long_mode ? 0 : (int) $this->generation ) + 1;
		}

		/**
		 * Read or create the Redis generation counter for this request.
		 *
		 * A missing counter (never created, evicted, deleted by a disable) is
		 * seeded with SET NX, so concurrent requests agree on one value. The
		 * database floor is read only here and on a flush, so a normal request
		 * adds no query.
		 *
		 * @return int
		 */
		private function resolve_redis_generation( $missing = false ) {
			$key = $this->salt . self::REDIS_COUNTER_SUFFIX;
			if ( $this->long_mode ) {
				// The old counter's value is a millisecond time: a short
				// counter seeded past it would carry nine letters on every
				// key for good. A short seed stays above the floor and the
				// short generations this request used (generation_seed()).
				$this->long_mode  = false;
				$this->generation = null;
			}
			try {
				$this->generation_private = false;
				// A counter this request already found missing is seeded
				// straight away: SET NX followed by GET adopts the one another
				// request may have created since. Otherwise both counters are
				// read in one MGET: the old one, while it exists, is the one
				// this request follows (see $long_mode).
				$vals = $missing ? array( null, null ) : $this->redis_mget( array(), true, true );
				if ( null === $this->conn ) {
					// The breaker tripped: nothing is read or written again
					// this request, so any generation will do.
					$this->long_mode          = false;
					$this->generation_private = true;
					return $this->generation_seed();
				}
				if ( is_array( $vals ) ) {
					$reading = $this->counter_reading( $vals );
					if ( null !== $reading ) {
						$this->retire_short_counter( $vals );
						$this->long_mode = $reading[0];
						return $reading[1];
					}
				}
				$this->long_mode = false;
				$seed            = $this->generation_seed();
				$replies         = $this->redis_pipeline(
					array(
						array( 'SET', $key, (string) $seed, 'NX' ),
						array( 'GET', $key ),
					)
				);
				if ( is_array( $replies ) && $this->is_generation_value( $replies[1] ) ) {
					return (int) $replies[1];
				}
				$this->generation_private = true;
				return $seed;
			} catch ( \Throwable $e ) {
				// Unreadable counter: a fresh generation nobody else uses
				// misses every read, which is safe, where guessing an old one
				// could serve values a flush retired.
				$this->long_mode          = false;
				$this->generation_private = true;
				return $this->generation_seed();
			}
		}

		/**
		 * The two Redis counters: the short keys' `{salt}:gen` and the long
		 * keys' `{salt}:generation` (see $long_mode).
		 *
		 * @return string[]
		 */
		private function counter_keys() {
			return array( $this->salt . self::REDIS_COUNTER_SUFFIX, $this->long_salt() . self::LEGACY_COUNTER_SUFFIX );
		}

		/**
		 * Which counter a pair of counter replies (counter_keys() order)
		 * names: the old one while it exists, since a drop-in from before
		 * #1181 may still flush it, else the short keys' one.
		 *
		 * @param mixed $vals Replies for counter_keys().
		 * @return array{0:bool,1:int}|null Long layout or not, and the
		 *                                  generation; null when neither
		 *                                  counter holds a generation.
		 */
		private function counter_reading( $vals ) {
			if ( ! is_array( $vals ) ) {
				return null;
			}
			$vals = array_values( $vals );
			if ( $this->is_generation_value( $vals[1] ?? null ) ) {
				return array( true, (int) $vals[1] );
			}
			if ( $this->is_generation_value( $vals[0] ?? null ) ) {
				return array( false, (int) $vals[0] );
			}
			return null;
		}

		/**
		 * Delete the short keys' counter when the old counter is back beside
		 * it, after raising its floor to the generation it held.
		 *
		 * The old counter comes back only when a drop-in from before #1181
		 * runs again against this Redis. Its flushes move only the old
		 * counter, so the short generation in use before must never be read
		 * again: with the counter gone and the floor above it, the next
		 * short generation is a new one, whatever was flushed meanwhile.
		 *
		 * @param mixed $vals Replies for counter_keys().
		 * @return void
		 */
		private function retire_short_counter( $vals ) {
			$vals = is_array( $vals ) ? array_values( $vals ) : array();
			if ( ! $this->is_generation_value( $vals[1] ?? null ) || ! $this->is_generation_value( $vals[0] ?? null ) ) {
				return;
			}
			$this->persist_floor_row( self::REDIS_FLOOR_OPTION, (int) $vals[0] );
			$this->short_gen = max( $this->short_gen, (int) $vals[0] );
			$this->redis_command( array( 'DEL', $this->salt . self::REDIS_COUNTER_SUFFIX ) );
		}

		/**
		 * Switch this request to a generation, and to the key layout of the
		 * counter it came from.
		 *
		 * @param int  $gen  Generation.
		 * @param bool $long True for the long layout (see $long_mode).
		 * @return void
		 */
		private function set_generation( $gen, $long ) {
			$this->generation = (int) $gen;
			$this->long_mode  = (bool) $long;
			if ( ! $this->long_mode ) {
				$this->short_gen = max( $this->short_gen, (int) $gen );
			}
		}

		/**
		 * Schedule the reclaim event at the end of the request. Once per
		 * request, however many times it flushed.
		 */
		private function queue_reclaim() {
			if ( $this->reclaim_queued || ! function_exists( 'add_action' ) ) {
				return;
			}
			$this->reclaim_queued = true;
			add_action( 'shutdown', array( $this, 'schedule_reclaim' ) );
		}

		/**
		 * At the end of a request that flushed: delete what the flush
		 * retired for up to SHUTDOWN_RECLAIM_BUDGET seconds, then make sure
		 * the reclaim event is due within 30 seconds for whatever is left.
		 *
		 * The event carries no arguments, so wp_next_scheduled() sees one
		 * queued by any earlier flush. One due later (the upgrade queues one
		 * five minutes out) is moved forward: core refuses a second event
		 * within ten minutes of it, so the flush used to wait for it (#935).
		 *
		 * @return void
		 */
		public function schedule_reclaim() {
			if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_single_event' ) ) {
				return;
			}
			// Disabling Object Cache flushes, then removes this file in the same request.
			if ( defined( 'WP_CONTENT_DIR' ) && ! file_exists( WP_CONTENT_DIR . '/object-cache.php' ) ) {
				return;
			}
			$this->shutdown_reclaim();
			try {
				$due  = time() + 30;
				$next = wp_next_scheduled( self::RECLAIM_HOOK );
				if ( false !== $next && $next > $due && function_exists( 'wp_unschedule_event' ) && true === wp_unschedule_event( $next, self::RECLAIM_HOOK ) ) {
					$next = false;
				}
				if ( false === $next ) {
					wp_schedule_single_event( $due, self::RECLAIM_HOOK );
				}
			} catch ( \Throwable $e ) {
				// The keys stay unreachable either way; the next flush retries.
				unset( $e );
			}
		}

		/**
		 * One bounded slice of the plugin's reclaim, in the request that
		 * flushed. Without it the retired generation stayed whole until
		 * WP-Cron ran, which on a site with WP-Cron off or no traffic is a
		 * long time, and on a `noeviction` Redis fills it. Only while this
		 * request still uses Redis: never after the breaker tripped, in the
		 * backoff or under the disable constant.
		 *
		 * @return void
		 */
		private function shutdown_reclaim() {
			if ( 'redis' !== $this->backend || ! $this->persistent || null === $this->conn || '' !== $this->disabled_by ) {
				return;
			}
			if ( ! class_exists( '\\XSpeed\\Object_Cache' ) || ! method_exists( '\\XSpeed\\Object_Cache', 'reclaim' ) ) {
				return;
			}
			$budget = self::SHUTDOWN_RECLAIM_BUDGET;
			if ( function_exists( 'apply_filters' ) ) {
				/**
				 * Seconds the request that flushed the object cache may spend
				 * deleting the values the flush retired, at shutdown. 0 leaves
				 * them all to the reclaim event. At most 5.
				 *
				 * @param float $budget Seconds, 0.25 by default.
				 */
				$budget = (float) apply_filters( 'xspeed_oc_shutdown_reclaim_budget', $budget );
			}
			if ( $budget <= 0 ) {
				return;
			}
			try {
				\XSpeed\Object_Cache::reclaim( null, min( 5.0, $budget ) );
			} catch ( \Throwable $e ) {
				// The event below deletes what this slice could not.
				unset( $e );
			}
		}

		/**
		 * Advance this site's namespace generation, invalidating every key
		 * built from it in Memcached.
		 *
		 * @return bool
		 */
		private function bump_generation() {
			$key     = $this->generation_key();
			$current = $this->generation();
			$new     = $this->increment_counter( $key, 1 );

			// Memcached refuses to increment a counter that does not exist,
			// either never seeded or evicted under LRU. Seed it with add(),
			// which only succeeds when the key is still absent; losing that
			// race means another request created it, so increment again.
			if ( false === $new ) {
				try {
					// A string: the bundled client types this parameter.
					$seeded = $this->conn->add( $key, (string) ( $current + 1 ), 0 );
				} catch ( \Throwable $e ) {
					$seeded = false;
				}
				$new = $seeded ? $current + 1 : $this->increment_counter( $key, 1 );
			}

			// A re-seeded counter may be below the database floor. Increment
			// by the difference so a concurrent flush is never overwritten.
			if ( false !== $new && $new <= $current ) {
				$new = $this->increment_counter( $key, $current + 1 - $new );
			}

			if ( false === $new || $new <= $current ) {
				return false;
			}

			$this->generation = (int) $new;
			$this->persist_generation_floor( $this->generation );
			return true;
		}

		/**
		 * Atomically add to a counter on whichever client is connected.
		 *
		 * @param string $key Counter key.
		 * @param int    $by  Amount to add.
		 * @return int|false The new value, or false when the counter write fails.
		 */
		private function increment_counter( $key, $by ) {
			try {
				if ( 'builtin-memcached' === $this->client ) {
					$new = $this->conn->incr( $key, $by );
				} else {
					$new = $this->conn->increment( $key, $by );
				}
			} catch ( \Throwable $e ) {
				return false;
			}
			return is_numeric( $new ) ? (int) $new : false;
		}

		/**
		 * The counter key holding this site's namespace generation. Salted, so
		 * each site owns its own counter on a shared daemon.
		 *
		 * @return string
		 */
		private function generation_key() {
			if ( 'redis' === $this->backend ) {
				return $this->long_mode ? $this->long_salt() . self::LEGACY_COUNTER_SUFFIX : $this->salt . self::REDIS_COUNTER_SUFFIX;
			}
			// Memcached keeps the key it has always used, so an upgrade does
			// not lose the generation a site is on.
			return $this->salt . '.xspeed-oc-gen';
		}

		/**
		 * The option row holding this backend's generation floor.
		 *
		 * @return string
		 */
		private function floor_option() {
			return 'redis' === $this->backend ? self::REDIS_FLOOR_OPTION : self::GENERATION_OPTION;
		}

		/**
		 * The options table holding the generation floor, or '' when the
		 * database cannot be queried yet.
		 *
		 * Always the NETWORK-wide table. On multisite $wpdb->options points at
		 * the current blog's table, but the salt and the generation have no
		 * blog component — they namespace the whole install, global groups
		 * included. Storing the floor per blog would let a purge on blog 2 go
		 * unseen by blog 1, so an eviction there would rewind the namespace and
		 * resurrect the shared blog-details / blog-lookup entries that are the
		 * original bug.
		 *
		 * @param object $wpdb The database handle.
		 * @return string Table name, or '' when unusable.
		 */
		private function generation_table( $wpdb ) {
			if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
				return '';
			}

			// During wp-admin/install.php and `wp core install` the drop-in is
			// already live while the options table does not exist yet. A query
			// then emits a database error that our try/catch cannot suppress,
			// because get_var() reports rather than throws.
			if ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) {
				return '';
			}

			$base = isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : '';
			if ( '' !== $base ) {
				return $base . 'options';
			}

			return isset( $wpdb->options ) ? (string) $wpdb->options : '';
		}

		/**
		 * The lowest generation this site may use, read from the database.
		 *
		 * The counter lives in the cache it namespaces, and either backend
		 * can evict it; the database cannot, so this is what stops an
		 * eviction from rewinding the namespace and resurrecting keys a Purge
		 * already cleared.
		 *
		 * Read straight through $wpdb rather than get_option(), because the
		 * options API routes through this very cache and would recurse. Returns
		 * 1 whenever the database is not available yet; the drop-in loads
		 * before $wpdb exists, and on those early requests nothing has been
		 * flushed anyway.
		 *
		 * @return int
		 */
		private function generation_floor() {
			if ( null !== $this->generation_floor ) {
				return $this->generation_floor;
			}

			$this->generation_floor = 1;

			if ( ! isset( $GLOBALS['wpdb'] ) ) {
				return $this->generation_floor;
			}

			$wpdb  = $GLOBALS['wpdb'];
			$table = $this->generation_table( $wpdb );
			if ( '' === $table ) {
				return $this->generation_floor;
			}

			try {
				$val = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT option_value FROM {$table} WHERE option_name = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is derived from $wpdb, never user input.
						$this->floor_option()
					)
				);
				if ( is_numeric( $val ) && (int) $val > 1 ) {
					$this->generation_floor = (int) $val;
				}
			} catch ( \Throwable $e ) {
				$this->generation_floor = 1;
			}

			return $this->generation_floor;
		}

		/**
		 * Whether this request's reads should miss without a command because
		 * the counter is missing and the floor has not been read.
		 *
		 * A missing counter means a new generation that holds nothing this
		 * request may answer from, so a miss loses nothing. Seeding it needs
		 * the database floor, and on the main site that row is autoloaded:
		 * the alloptions query WordPress runs on this request's first page of
		 * misses brings it, and take_floor() reads it from the add() that
		 * follows. That saves the floor's own query on every page after
		 * Redis lost the counter (#1028). The first write, or any other path
		 * that needs the generation, resolves it as before, reading the floor
		 * from the database if alloptions has not brought it.
		 *
		 * @return bool True when the read must miss.
		 */
		private function defer_generation() {
			if ( $this->generation_pending ) {
				return true;
			}
			if ( 'redis' !== $this->backend || ! $this->persistent || ! $this->conn || null !== $this->generation_floor || ! $this->floor_in_alloptions() ) {
				return false;
			}
			try {
				$vals = $this->redis_mget( array(), true, true );
			} catch ( \Throwable $e ) {
				return false;
			}
			if ( null === $this->conn || ! is_array( $vals ) ) {
				return false;
			}
			$reading = $this->counter_reading( $vals );
			if ( null !== $reading ) {
				$this->retire_short_counter( $vals );
				$this->generation_private = false;
				$this->set_generation( $reading[1], $reading[0] );
				return false;
			}
			if ( ( null !== $vals[0] && false !== $vals[0] ) || ( null !== $vals[1] && false !== $vals[1] ) ) {
				// Not a counter: leave it to resolve_redis_generation().
				return false;
			}
			$this->generation_pending = true;
			return true;
		}

		/**
		 * Resolve a pending generation now, for an operation whose answer
		 * depends on what the live generation holds (incr, decr, replace).
		 *
		 * @return void
		 */
		private function settle_generation() {
			if ( $this->generation_pending ) {
				$this->generation();
			}
		}

		/**
		 * Whether this blog's alloptions is read from the table holding the
		 * floor, so the floor row arrives with it.
		 *
		 * @return bool
		 */
		private function floor_in_alloptions() {
			if ( ! isset( $GLOBALS['wpdb'] ) || ! isset( $GLOBALS['wpdb']->options ) ) {
				return false;
			}
			$table = $this->generation_table( $GLOBALS['wpdb'] );
			return '' !== $table && (string) $GLOBALS['wpdb']->options === $table;
		}

		/**
		 * Take the floor from alloptions as WordPress stores it after its
		 * query, while the counter is pending.
		 *
		 * Only while pending: every read of this request then missed, so
		 * alloptions came from the database after the counter was found
		 * missing, which is when the floor used to be read. A blog whose
		 * alloptions has no floor row (the row was never created or is not
		 * autoloaded) leaves it to the database read.
		 *
		 * @param string $key   Cache key.
		 * @param mixed  $data  Value.
		 * @param string $group Cache group.
		 * @return void
		 */
		private function take_floor( $key, $data, $group ) {
			if ( 'alloptions' !== $key || 'options' !== $group || ! is_array( $data ) || ! array_key_exists( $this->floor_option(), $data ) || ! $this->floor_in_alloptions() ) {
				return;
			}
			$val                    = $data[ $this->floor_option() ];
			$this->generation_floor = is_numeric( $val ) && (int) $val > 1 ? (int) $val : 1;
		}

		/**
		 * Persist the generation as the new floor, so an eviction of the cached
		 * counter cannot rewind past it.
		 *
		 * The upsert only ever raises the stored value: two flushes finishing
		 * out of order must not leave the lower generation as the floor.
		 *
		 * @param int $generation The generation just written.
		 * @return void
		 */
		private function persist_generation_floor( $generation ) {
			if ( $this->long_mode ) {
				// The old counter's floor, read by a drop-in from before
				// #1181 when it seeds that counter again.
				$this->persist_floor_row( self::GENERATION_OPTION, $generation );
				return;
			}
			if ( $this->persist_floor_row( $this->floor_option(), $generation ) ) {
				$this->generation_floor = max( (int) $this->generation_floor, (int) $generation );
			}
		}

		/**
		 * Raise a generation floor row to $generation, never lower it.
		 *
		 * @param string $option     Option name.
		 * @param int    $generation Generation.
		 * @return bool True when the query ran.
		 */
		private function persist_floor_row( $option, $generation ) {
			if ( ! isset( $GLOBALS['wpdb'] ) ) {
				return false;
			}

			$wpdb  = $GLOBALS['wpdb'];
			$table = $this->generation_table( $wpdb );
			if ( '' === $table || ! method_exists( $wpdb, 'query' ) ) {
				return false;
			}

			try {
				// Upsert without the options API, which would recurse through
				// this cache. Autoloaded, so the alloptions query brings it
				// after Redis lost the counter (defer_generation()).
				$wpdb->query(
					$wpdb->prepare(
						"INSERT INTO {$table} (option_name, option_value, autoload)
						 VALUES (%s, %s, 'yes')
						 ON DUPLICATE KEY UPDATE autoload = 'yes', option_value = IF( CAST( option_value AS UNSIGNED ) < CAST( VALUES(option_value) AS UNSIGNED ), VALUES(option_value), option_value )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is derived from $wpdb, never user input.
						$option,
						(string) (int) $generation
					)
				);
				return true;
			} catch ( \Throwable $e ) {
				// Best effort: the cached counter still carries the flush for
				// as long as it survives.
				return false;
			}
		}

		/**
		 * Read this site's namespace generation, once per request.
		 *
		 * @return int
		 */
		private function generation() {
			if ( null !== $this->generation ) {
				return $this->generation;
			}

			if ( 'redis' === $this->backend ) {
				$missing                  = $this->generation_pending;
				$this->generation_pending = false;
				$this->long_mode = false;
				$this->set_generation( $this->persistent && $this->conn ? $this->resolve_redis_generation( $missing ) : 1, $this->long_mode );
				return $this->generation;
			}

			// The floor comes from the database, because the counter lives in
			// the cache it namespaces and Memcached can evict it under LRU.
			// Falling back to generation 1 after an eviction would re-expose
			// the keys an earlier Purge cleared, so the DB copy — which cannot
			// be evicted — is what the generation may never drop below.
			$this->generation = $this->generation_floor();

			if ( 'memcached' === $this->backend && $this->persistent ) {
				try {
					$val = $this->conn->get( $this->generation_key() );
					if ( is_numeric( $val ) && (int) $val > $this->generation ) {
						$this->generation = (int) $val;
					}
				} catch ( \Throwable $e ) {
					// Unreadable counter — the floor still applies, so a
					// previous flush is never undone.
					$this->generation = max( 1, $this->generation );
				}
			}

			return $this->generation;
		}

		/**
		 * Escape Redis glob metacharacters so a literal string matches only
		 * itself inside a SCAN MATCH pattern.
		 *
		 * The salt and group name are interpolated into the flush patterns
		 * below, and neither is guaranteed to be glob-safe: an explicit Cache
		 * Key Prefix is whatever the user typed, and a host-pinned
		 * WP_CACHE_KEY_SALT is whatever the host wrote (WordPress builds these
		 * from the site URL, so punctuation is normal). Left unescaped, `*`,
		 * `?` and `[...]` are wildcards — `wp_[dev]site_:*` matches a
		 * NEIGHBOURING site's `wp_dsite_:*` keys, so purging one site deletes
		 * another site's cache. A bare `*` prefix matches everything and
		 * empties the whole Redis DB, which is the exact damage the scoped
		 * flush exists to prevent.
		 *
		 * Redis's stringmatchlen() treats `\` as the escape character, so
		 * backslash-prefixing each metacharacter makes it literal. `\` itself
		 * is escaped first, or escaping the others would be undone.
		 *
		 * @param string $literal Text to match literally.
		 * @return string Glob-safe form of $literal.
		 */
		private function escape_glob( $literal ) {
			return str_replace(
				array( '\\', '*', '?', '[', ']' ),
				array( '\\\\', '\\*', '\\?', '\\[', '\\]' ),
				(string) $literal
			);
		}

		/**
		 * Delete matching Redis keys, or return -1 if any scan or deletion fails.
		 * Literal glob segments must pass through escape_glob(). (FBS-83119)
		 */
		private function delete_redis_pattern( $pattern, $filter ) {
			if ( 'redis' !== $this->backend || ! $this->conn ) {
				return -1;
			}
			$this->wrote = true;
			try {
				if ( method_exists( $this->conn, 'delete_by_pattern' ) ) {
					$deleted = $this->conn->delete_by_pattern( $pattern, 500, $filter );
					if ( false === $deleted && $this->builtin_dropped() ) {
						// The bundled client answers a timeout with false and a closed socket.
						$this->fail( 'timeout' );
					}
					return false === $deleted ? -1 : $deleted;
				}
				if ( $this->ext_client() ) {
					$deleted = 0;
					$cursor  = '0';
					do {
						// scan() conflates an empty page with failure. The raw
						// reply keeps the cursor and keys separate in both cases.
						$reply = $this->conn->rawCommand( 'SCAN', $cursor, 'MATCH', $pattern, 'COUNT', '500' );
						if ( ! is_array( $reply ) || count( $reply ) !== 2 || ! is_string( $reply[0] ) || ! ctype_digit( $reply[0] ) || ! is_array( $reply[1] ) ) {
							return -1;
						}
						foreach ( $reply[1] as $key ) {
							if ( ! is_string( $key ) ) {
								return -1;
							}
						}
						$cursor = $reply[0];
						$keys   = preg_grep( $filter, $reply[1] );
						if ( ! empty( $keys ) ) {
							$keys = array_values( $keys );
							$n    = $this->conn->unlink( $keys );
							// Redis before 4.0 has no UNLINK; any other error is a failure.
							if ( false === $n && 0 === strpos( (string) $this->conn->getLastError(), 'ERR unknown command' ) ) {
								$this->conn->clearLastError();
								$n = $this->conn->del( $keys );
							}
							if ( false === $n ) {
								return -1;
							}
							$deleted += $n;
						}
					} while ( '0' !== $cursor );
					return $deleted;
				}
			} catch ( \Throwable $e ) {
				$this->record_flush_failure( $e->getMessage() );
				if ( ! $this->connection_alive() ) {
					$this->fail( $this->transport_reason( $e ) );
				}
				return -1;
			}
			return -1;
		}

		/**
		 * Load xSpeed's own Memcached_Client (pure-PHP) on demand, the same
		 * way load_builtin_client() loads the Redis one.
		 */
		private function load_builtin_memcached() {
			return $this->load_builtin( '\\XSpeed\\Memcached_Client', 'class-memcached-client.php' );
		}

		public function flush_runtime() {
			$this->cache = array();
			if ( null !== $this->ext_change ) {
				$this->ext_changed( null );
			}
			return true;
		}

		public function flush_group( $group ) {
			$group = $this->group( $group );
			$veto  = function_exists( 'apply_filters' ) ? apply_filters( 'xspeed_oc_pre_flush_group', null, $group ) : null;
			if ( null !== $veto ) {
				$this->flushed( 'group', $group, (bool) $veto, true );
				return (bool) $veto;
			}
			$ok = $this->flush_group_now( $group );
			$this->flushed( 'group', $group, $ok, false );
			return $ok;
		}

		private function flush_group_now( $group ) {

			if ( null !== $this->ext_change ) {
				$this->ext_changed( null );
			}
			// Runtime copy first — drop every in-request entry for this group.
			$needle = $this->full_key( '', $group );
			foreach ( array_keys( $this->cache ) as $id ) {
				if ( 0 === strpos( $id, $needle ) ) {
					unset( $this->cache[ $id ] );
				}
			}

			// Persistent store: actually evict the group's keys from Redis so a
			// targeted invalidation (core or third-party calling
			// wp_cache_flush_group) stops serving stale data — previously this
			// was a runtime-only no-op against the backend. The key layout is
			// salt:{G}{blog}.{group}:{key}, so match salt:{G}*.{group}:* and
			// keep the keys whose part after {G} is a site id or nothing, to
			// cover both blog-prefixed and global groups for this site's
			// namespace. Every key of the group goes, whatever its name: one
			// left would be served after its flush. A salt that starts with
			// this head (`{salt}:B.shop` for the group `shop`) loses its keys
			// too, which only costs it a miss (#1182).
			// (FBS-83119)
			// Only the current generation holds live values; older ones are
			// already unreachable and the reclaim event deletes them. The
			// counter is read again first, since another request may have
			// flushed since this one resolved it. A flush landing during the
			// scan retires the whole generation, this group included.
			if ( $this->is_persistent_group( $group ) && 'redis' === $this->backend && '' !== $this->salt && $this->conn ) {
				try {
					$gen = $this->refresh_generation();
					if ( $this->long_mode ) {
						$deleted = -1 !== $this->delete_redis_pattern(
							$this->escape_glob( $this->long_salt() ) . ':g' . $gen . ':*:' . $this->escape_glob( $group ) . ':*',
							'/\A' . preg_quote( $this->long_salt(), '/' ) . ':g' . $gen . ':[0-9]+:' . preg_quote( $group, '/' ) . ':/'
						);
					} else {
						$token   = self::gen_token( $gen );
						$deleted = -1 !== $this->delete_redis_pattern(
							$this->escape_glob( $this->salt ) . ':' . $token . '*.' . $this->escape_glob( $group ) . ':*',
							'/\A' . preg_quote( $this->salt, '/' ) . ':' . $token . '(?:[1-9][0-9]*)?\.' . preg_quote( $group, '/' ) . ':/'
						);
					}
				} catch ( \Throwable $e ) {
					$deleted = false;
				}
				if ( ! $deleted && ! $this->persistent ) {
					// A timeout on the counter read or the scan trips the
					// breaker without throwing; the group's old values are
					// still in Redis for the next request. (#989)
					$this->note_lost_write( $group );
				}
				return $deleted;
			}
			$this->note_lost_write( $group );
			// Memcached cannot list a group's keys, so the stored copies stay
			// readable; say so rather than report a flush that did not
			// happen. wp_cache_supports( 'flush_group' ) answers the same.
			// (#977)
			if ( 'memcached' === $this->backend && $this->is_persistent_group( $group ) ) {
				return false;
			}
			return true;
		}

		/**
		 * Delete every key one site of a network owns, and nothing else:
		 * network-wide groups (users, site options) and the other sites keep
		 * their values. Only the current generation holds live values.
		 *
		 * Unlike a full flush this does not move the generation, so another
		 * request already running on that site keeps the copies it read, as
		 * with flush_group().
		 *
		 * @param int|null $blog_id Site id, or null for the current site.
		 * @return bool|null True when the site's keys are gone, false when
		 *                   Redis failed, null when this cache can't do it
		 *                   (single site, or Memcached, which can't list
		 *                   its keys) and the caller should flush another way.
		 */
		public function flush_blog( $blog_id = null ) {
			$blog = null === $blog_id ? (int) $this->blog_prefix : (int) $blog_id;
			if ( ! $this->multisite || $blog < 1 || 'redis' !== $this->backend ) {
				return null;
			}

			if ( null !== $this->ext_change ) {
				$this->ext_changed( null );
			}
			$needle = $this->salt . ':' . $blog . ':';
			foreach ( array_keys( $this->cache ) as $id ) {
				if ( 0 === strpos( $id, $needle ) ) {
					unset( $this->cache[ $id ] );
				}
			}

			if ( ! $this->persistent || ! $this->conn ) {
				// Retired as a whole once Redis is back.
				$this->note_lost_write( null );
				return true;
			}
			if ( '' === $this->salt ) {
				return false;
			}
			try {
				$gen  = $this->refresh_generation();
				$head = $this->long_mode ? $this->long_salt() . ':g' . $gen . ':' . $blog . ':' : $this->salt . ':' . self::gen_token( $gen ) . $blog . '.';
				return -1 !== $this->delete_redis_pattern(
					$this->escape_glob( $head ) . '*',
					'/\A' . preg_quote( $head, '/' ) . '/'
				);
			} catch ( \Throwable $e ) {
				if ( ! $this->connection_alive() ) {
					$this->fail( $this->transport_reason( $e ) );
					$this->note_lost_write( null );
				}
				return false;
			}
		}

		public function close() {
			$this->readonly_stop( false );
			if ( null !== $this->replica ) {
				try {
					$this->replica->close();
				} catch ( \Throwable $e ) {
					unset( $e );
				}
				$this->replica = null;
			}
			if ( $this->persistent && $this->conn ) {
				try {
					if ( 'redis' === $this->backend ) {
						$this->conn->close();
					} else {
						$this->conn->quit();
					}
				} catch ( \Throwable $e ) {
					// ignore
				}
			}
			return true;
		}

		// --- Group config ---------------------------------------------------

		public function add_global_groups( $groups ) {
			foreach ( (array) $groups as $g ) {
				$this->global_groups[ $g ] = true;
			}
		}

		public function add_non_persistent_groups( $groups ) {
			foreach ( (array) $groups as $g ) {
				$this->non_persistent_groups[ $g ] = true;
			}
		}

		public function switch_to_blog( $blog_id ) {
			$this->blog_prefix = $this->multisite ? (int) $blog_id : 0;
		}

		/**
		 * CLIENT INFO of this request's own Redis connection, or null. Only
		 * the switch summary's command count calls it, never a cache read.
		 *
		 * @return string|null
		 */
		public function redis_client_info() {
			if ( 'redis' !== $this->backend || null === $this->conn ) {
				return null;
			}
			try {
				$raw = $this->ext_client()
					? $this->conn->rawCommand( 'CLIENT', 'INFO' )
					: ( method_exists( $this->conn, 'client_info' ) ? $this->conn->client_info() : false );
			} catch ( \Throwable $e ) {
				return null;
			}
			return is_string( $raw ) ? $raw : null;
		}

		/** @return array{backend:string,persistent:bool,hits:int,misses:int} */
		public function stats() {
			return array(
				'backend'    => $this->backend,
				'persistent' => $this->persistent,
				'hits'       => $this->cache_hits,
				'misses'     => $this->cache_misses,
			);
		}

		// --- Insights (#937) ------------------------------------------------
		// Read by Site Health, the dashboard widget, Query Monitor and the
		// CLI. Nothing here runs unless one of them asks.

		/**
		 * This request's counters.
		 *
		 * @return array{hits:int,misses:int,groups:array<string,array{hits:int,misses:int}>,time:float,calls:int,commands:int,client:string}
		 */
		public function request_stats() {
			$groups = array();
			foreach ( array( 'hits' => $this->group_hits, 'misses' => $this->group_misses ) as $kind => $counts ) {
				foreach ( $counts as $group => $n ) {
					$group = $this->group( $group );
					if ( ! isset( $groups[ $group ] ) ) {
						$groups[ $group ] = array( 'hits' => 0, 'misses' => 0 );
					}
					$groups[ $group ][ $kind ] += $n;
				}
			}
			return array(
				'hits'   => $this->cache_hits,
				'misses' => $this->cache_misses,
				'groups' => $groups,
				'time'   => $this->backend_time,
				'calls'    => $this->backend_calls,
				'commands' => $this->backend_commands,
				'client'   => $this->client,
			);
		}

		/**
		 * Redis key for one stats bucket. `{salt}:stats:` has no digit or
		 * `g` plus digits after the salt, so flushes, the reclaim sweep and
		 * cleanup never match it; the TTL removes it.
		 */
		public function stats_key( $bucket ) {
			return $this->salt . ':stats:' . $bucket;
		}

		/**
		 * The salt of the long keys before #1181 and their counter (see
		 * $lsalt); the stats key's salt when the two are the same.
		 *
		 * @return string
		 */
		public function legacy_salt() {
			return $this->long_salt();
		}

		/** $lsalt, or $salt when none was set. */
		private function long_salt() {
			return '' !== $this->lsalt ? $this->lsalt : $this->salt;
		}

		/**
		 * Add one request's counters to a stats bucket: HINCRBY per field and
		 * an EXPIRE, in one round trip. Only sampled requests call this.
		 *
		 * @param string             $bucket Bucket id.
		 * @param array<string,int>  $fields Field => amount.
		 * @param int                $ttl    Seconds the bucket lives.
		 * @return array|false The replies, in field order then EXPIRE, or false.
		 */
		public function record_sample( $bucket, array $fields, $ttl ) {
			if ( ! $this->persistent || 'redis' !== $this->backend || ! $this->conn || '' === $this->salt ) {
				return false;
			}
			$key = $this->stats_key( $bucket );
			try {
				if ( 'phpredis' === $this->client ) {
					$pipe = $this->conn->multi( \Redis::PIPELINE );
					foreach ( $fields as $field => $by ) {
						$pipe->hIncrBy( $key, (string) $field, (int) $by );
					}
					$pipe->expire( $key, (int) $ttl );
					$out = $pipe->exec();
					return is_array( $out ) ? array_values( $out ) : false;
				}
				if ( ! method_exists( $this->conn, 'pipeline' ) ) {
					return false;
				}
				$commands = array();
				foreach ( $fields as $field => $by ) {
					$commands[] = array( 'HINCRBY', $key, (string) $field, (string) (int) $by );
				}
				$commands[] = array( 'EXPIRE', $key, (string) (int) $ttl );
				$out        = $this->conn->pipeline( $commands );
				return is_array( $out ) ? array_values( $out ) : false;
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		/**
		 * Store server readings (memory, evicted keys) in a bucket that
		 * record_sample() just created, so the key already has its TTL. The
		 * first sample of each bucket calls this, so at most once a bucket.
		 *
		 * @param string            $bucket Bucket id.
		 * @param array<string,int> $fields Field => value.
		 */
		public function record_gauges( $bucket, array $fields ) {
			if ( ! $this->persistent || 'redis' !== $this->backend || ! $this->conn || '' === $this->salt || ! $fields ) {
				return false;
			}
			$cmd = array( 'HSET', $this->stats_key( $bucket ) );
			foreach ( $fields as $field => $value ) {
				$cmd[] = (string) $field;
				$cmd[] = (string) (int) $value;
			}
			try {
				if ( 'phpredis' === $this->client ) {
					return false !== $this->conn->rawCommand( ...$cmd );
				}
				return method_exists( $this->conn, 'pipeline' ) && is_array( $this->conn->pipeline( array( $cmd ) ) );
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		/**
		 * Run read-only diagnostic commands (INFO, DBSIZE, PING, HGETALL) on
		 * the live connection, so the answer is about the connection this
		 * site actually uses. Admin screens only, never the front end.
		 *
		 * @param array<int,string[]> $commands Each entry is one command's args.
		 * @return array|false Raw replies in order, false when not connected.
		 */
		public function diagnostic_commands( array $commands ) {
			if ( ! $this->persistent || 'redis' !== $this->backend || ! $this->conn ) {
				return false;
			}
			$allowed = array( 'INFO' => true, 'DBSIZE' => true, 'PING' => true, 'HGETALL' => true );
			foreach ( $commands as $cmd ) {
				if ( ! isset( $allowed[ strtoupper( (string) ( $cmd[0] ?? '' ) ) ] ) ) {
					return false;
				}
			}
			try {
				if ( 'phpredis' === $this->client ) {
					// A chart reads hundreds of buckets; one pipeline keeps
					// that to one round trip.
					$only_hgetall = array() !== $commands;
					foreach ( $commands as $cmd ) {
						$only_hgetall = $only_hgetall && 'HGETALL' === strtoupper( (string) $cmd[0] );
					}
					if ( $only_hgetall ) {
						$pipe = $this->conn->multi( \Redis::PIPELINE );
						foreach ( $commands as $cmd ) {
							$pipe->hGetAll( (string) $cmd[1] );
						}
						$out = $pipe->exec();
						return is_array( $out ) ? array_values( $out ) : false;
					}
					$out = array();
					foreach ( $commands as $cmd ) {
						$out[] = $this->conn->rawCommand( ...array_map( 'strval', $cmd ) );
					}
					return $out;
				}
				return method_exists( $this->conn, 'pipeline' ) ? $this->conn->pipeline( $commands ) : false;
			} catch ( \Throwable $e ) {
				return false;
			}
		}
	}
}
