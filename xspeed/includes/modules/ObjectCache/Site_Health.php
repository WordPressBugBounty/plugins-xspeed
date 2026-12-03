<?php
/**
 * Object cache rows in Tools → Site Health: tests on the Status tab and a
 * section on the Info tab. Every check reads INFO, HGETALL or PING on the
 * live connection; nothing scans keys. (#937)
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\ObjectCache;

defined( 'ABSPATH' ) || exit;

use XSpeed\Object_Cache;

final class Site_Health {

	public static function boot(): void {
		add_filter( 'site_status_tests', array( __CLASS__, 'tests' ) );
		add_filter( 'debug_information', array( __CLASS__, 'debug_information' ) );
	}

	/**
	 * Register the tests only when our drop-in is installed. Without it
	 * WordPress's own persistent object cache check already speaks, and a
	 * foreign drop-in is that plugin's to report on.
	 *
	 * @param array<string,array<string,mixed>> $tests
	 * @return array<string,array<string,mixed>>
	 */
	public static function tests( array $tests ): array {
		if ( ! Object_Cache::is_our_dropin_present() ) {
			return $tests;
		}
		$rows = array(
			'xspeed_oc_connection' => array( __( 'xSpeed object cache connection', 'xspeed' ), 'test_connection' ),
			'xspeed_oc_dropin'     => array( __( 'xSpeed object cache drop-in', 'xspeed' ), 'test_dropin' ),
			'xspeed_oc_eviction'   => array( __( 'Redis memory limit and eviction policy', 'xspeed' ), 'test_eviction' ),
			'xspeed_oc_latency'    => array( __( 'Redis response time', 'xspeed' ), 'test_latency' ),
			'xspeed_oc_client'     => array( __( 'Redis client version', 'xspeed' ), 'test_client' ),
			'xspeed_oc_opcache'    => array( __( 'OPcache memory', 'xspeed' ), 'test_opcache' ),
		);
		foreach ( $rows as $id => $row ) {
			$tests['direct'][ $id ] = array(
				'label' => $row[0],
				'test'  => array( __CLASS__, $row[1] ),
			);
		}
		return $tests;
	}

	/**
	 * @param string $status good|recommended|critical.
	 * @return array<string,mixed>
	 */
	private static function result( string $test, string $status, string $label, string $description, string $actions = '' ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Performance', 'xspeed' ),
				'color' => 'good' === $status ? 'blue' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => '<p>' . $description . '</p>',
			'actions'     => $actions,
			'test'        => $test,
		);
	}

	private static function panel_link(): string {
		return sprintf(
			'<p><a href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=xspeed#/cache/object-cache' ) ),
			esc_html__( 'Open the Object Cache settings', 'xspeed' )
		);
	}

	/** @return array<string,mixed> */
	public static function test_connection(): array {
		$oc = Insights::cache();
		if ( null !== $oc && $oc->is_persistent() ) {
			$stats = $oc->stats();
			return self::result(
				'xspeed_oc_connection',
				'good',
				__( 'The object cache is connected', 'xspeed' ),
				/* translators: 1: backend name (redis or memcached), 2: client name. */
				esc_html( sprintf( __( 'WordPress is storing objects in %1$s through %2$s.', 'xspeed' ), ucfirst( (string) $stats['backend'] ), $oc->client_name() ) )
			);
		}
		return self::result(
			'xspeed_oc_connection',
			'critical',
			__( 'The object cache is installed but not connected', 'xspeed' ),
			esc_html__( 'The xSpeed drop-in could not reach its backend, so each request keeps objects in memory only and every page goes back to the database. Check that Redis or Memcached is running and that the host, port and password are right.', 'xspeed' ),
			self::panel_link()
		);
	}

	/** @return array<string,mixed> */
	public static function test_dropin(): array {
		$current = Object_Cache::dropin_hash( true ) === Object_Cache::dropin_hash();
		if ( $current ) {
			return self::result(
				'xspeed_oc_dropin',
				'good',
				__( 'The object cache drop-in is current', 'xspeed' ),
				esc_html__( 'wp-content/object-cache.php is the copy that ships with this version of xSpeed.', 'xspeed' )
			);
		}
		$sync = ObjectCacheModule::dropin_sync_status();
		$why  = null !== $sync && '' !== $sync['last_error']
			/* translators: %s: the last update error. */
			? ' ' . sprintf( __( 'The last update attempt failed: %s', 'xspeed' ), $sync['last_error'] )
			: '';
		return self::result(
			'xspeed_oc_dropin',
			'recommended',
			__( 'The object cache drop-in is out of date', 'xspeed' ),
			esc_html( __( 'wp-content/object-cache.php differs from the copy in this version of xSpeed. xSpeed replaces it on the next admin or cron request; if that keeps failing, check that wp-content is writable.', 'xspeed' ) . $why ),
			self::panel_link()
		);
	}

	/** @return array<string,mixed> */
	public static function test_eviction(): array {
		$info = Insights::server_info();
		if ( null === $info ) {
			return self::not_redis( 'xspeed_oc_eviction', __( 'Redis memory settings', 'xspeed' ) );
		}
		$memory    = Insights::memory( $info );
		$evictions = Insights::evictions( Insights::series( 2 ) ?? array(), $memory['evicted'] );
		$verdict   = Insights::eviction_verdict( $memory, $evictions['per_hour'] );
		$facts     = sprintf(
			/* translators: 1: used memory, 2: memory limit or "no limit", 3: eviction policy, 4: evicted key count. */
			__( 'Used: %1$s. Limit: %2$s. Policy: %3$s. Keys evicted since Redis started: %4$s.', 'xspeed' ),
			size_format( $memory['used'], 1 ),
			$memory['max'] > 0 ? size_format( $memory['max'], 1 ) : __( 'no limit', 'xspeed' ),
			'' !== $memory['policy'] ? $memory['policy'] : __( 'unknown', 'xspeed' ),
			number_format_i18n( $memory['evicted'] )
		) . ' ' . ( null === $evictions['per_hour']
			? __( 'Evicted in the last hour: not known yet; it needs sampled requests at least 5 minutes apart.', 'xspeed' )
			/* translators: %s: keys evicted per hour. */
			: sprintf( __( 'Evicted in the last hour: %s.', 'xspeed' ), number_format_i18n( $evictions['per_hour'] ) ) );
		if ( 'good' === $verdict['status'] ) {
			return self::result(
				'xspeed_oc_eviction',
				'good',
				__( 'Redis has a memory limit and evicts old keys', 'xspeed' ),
				esc_html( $facts )
			);
		}
		$lines = array();
		foreach ( $verdict['problems'] as $problem ) {
			switch ( $problem ) {
				case 'no_maxmemory':
					$lines[] = __( 'Redis has no memory limit (maxmemory is 0), so it grows until the server runs out of memory.', 'xspeed' );
					break;
				case 'noeviction':
					$lines[] = __( 'The eviction policy is noeviction: once Redis is full it refuses new writes, and the cache stops storing anything. Set maxmemory-policy to allkeys-lru.', 'xspeed' );
					break;
				case 'volatile':
					$lines[] = __( 'A volatile-* policy only evicts keys that have an expiry, and most cached objects have none, so Redis fills up as if eviction were off. Set maxmemory-policy to allkeys-lru.', 'xspeed' );
					break;
				case 'evicting':
					/* translators: %s: keys evicted per hour. */
					$lines[] = sprintf( __( 'Redis evicted %s keys in the last hour. It is full, so cached values are dropped before they expire and pages go back to the database. Raise maxmemory.', 'xspeed' ), number_format_i18n( (int) $evictions['per_hour'] ) );
					break;
				case 'nearly_full':
					/* translators: %s: percent of maxmemory used. */
					$lines[] = sprintf( __( 'Redis is using %s%% of its memory limit.', 'xspeed' ), number_format_i18n( (float) $memory['percent'], 1 ) );
					break;
			}
		}
		return self::result(
			'xspeed_oc_eviction',
			'recommended',
			__( 'Redis memory settings can stop the object cache', 'xspeed' ),
			esc_html( implode( ' ', $lines ) ) . '</p><p>' . esc_html( $facts ),
			'<p>' . ( array( 'evicting' ) === $verdict['problems']
				? esc_html__( 'Ask your host to raise maxmemory in redis.conf.', 'xspeed' )
				: esc_html__( 'Ask your host to set maxmemory and maxmemory-policy allkeys-lru in redis.conf.', 'xspeed' ) ) . '</p>'
		);
	}

	/** @return array<string,mixed> */
	public static function test_latency(): array {
		$latency = Insights::latency();
		if ( null === $latency ) {
			return self::not_redis( 'xspeed_oc_latency', __( 'Redis response time', 'xspeed' ) );
		}
		$local = Insights::is_local_host( Insights::redis_host() );
		$warn  = Insights::latency_warn_ms( $local );
		$facts = sprintf(
			/* translators: 1: median milliseconds, 2: slowest milliseconds, 3: threshold in milliseconds. */
			$local ? __( 'Five PINGs: median %1$s ms, slowest %2$s ms. Redis runs on this server, so above %3$s ms is slow.', 'xspeed' ) : __( 'Five PINGs: median %1$s ms, slowest %2$s ms. Redis runs on another host, so above %3$s ms is slow.', 'xspeed' ),
			number_format_i18n( $latency['median'], 2 ),
			number_format_i18n( $latency['p95'], 2 ),
			number_format_i18n( $warn, 0 )
		);
		if ( ! Insights::latency_is_slow( $latency['p95'], $warn ) ) {
			return self::result(
				'xspeed_oc_latency',
				'good',
				__( 'Redis answers quickly', 'xspeed' ),
				esc_html( $facts )
			);
		}
		return self::result(
			'xspeed_oc_latency',
			'recommended',
			__( 'Redis is slow to answer, so the object cache slows the site', 'xspeed' ),
			esc_html(
				$facts . ' ' . sprintf(
					/* translators: %s: threshold in milliseconds. */
					__( 'A page makes dozens of round trips to Redis. Above %s ms each, the cache can cost more time than the database queries it saves. Use a Redis on the same server or network, or a Unix socket.', 'xspeed' ),
					number_format_i18n( $warn, 0 )
				)
			)
		);
	}

	/** @return array<string,mixed> */
	public static function test_client(): array {
		$facts   = Insights::client_facts();
		$verdict = Insights::client_verdict( $facts['client'], $facts['phpredis'], $facts['builtin_file'], $facts['our_file'], $facts['builtin_matches'] );
		$what    = 'phpredis' === $facts['client']
			/* translators: %s: phpredis version. */
			? sprintf( __( 'The drop-in talks to Redis through the phpredis extension %s.', 'xspeed' ), $facts['phpredis'] )
			: ( 'builtin' === $facts['client'] ? __( 'The drop-in talks to Redis through the client bundled with xSpeed.', 'xspeed' ) : __( 'The drop-in is not using a Redis client.', 'xspeed' ) );
		if ( 'good' === $verdict['status'] ) {
			return self::result( 'xspeed_oc_client', 'good', __( 'The Redis client is supported', 'xspeed' ), esc_html( $what ) );
		}
		$lines = array();
		foreach ( $verdict['problems'] as $problem ) {
			if ( 'old_phpredis' === $problem ) {
				/* translators: 1: installed phpredis version, 2: oldest supported version. */
				$lines[] = sprintf( __( 'phpredis %1$s is older than %2$s, the oldest release xSpeed supports. Older releases have connection and pipeline bugs that can lose writes. Ask your host to update the PHP redis extension.', 'xspeed' ), $facts['phpredis'], Insights::MIN_PHPREDIS );
			} elseif ( 'foreign_builtin' === $problem ) {
				/* translators: %s: path of the loaded file. */
				$lines[] = sprintf( __( 'The bundled Redis client was loaded from %s, an older copy that differs from the one in this version of xSpeed. Remove the other copy, or deactivate the plugin that ships it.', 'xspeed' ), $facts['builtin_file'] );
			}
		}
		return self::result(
			'xspeed_oc_client',
			'recommended',
			__( 'The Redis client is older than xSpeed supports', 'xspeed' ),
			esc_html( $what . ' ' . implode( ' ', $lines ) )
		);
	}

	/** @return array<string,mixed> */
	public static function test_opcache(): array {
		$status = function_exists( 'opcache_get_status' ) ? @opcache_get_status( false ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- opcache.restrict_api raises a warning; false is the answer we handle.
		$verdict = self::opcache_verdict( is_array( $status ) ? $status : null );
		$texts   = array(
			'off'  => array( 'recommended', __( 'OPcache is off', 'xspeed' ), __( 'PHP compiles every file on every request. Turn on opcache.enable in php.ini, or ask your host to.', 'xspeed' ) ),
			'full' => array( 'recommended', __( 'OPcache is full', 'xspeed' ), __( 'PHP has run out of OPcache memory or slots, so new files are compiled on every request. Raise opcache.memory_consumption or opcache.max_accelerated_files.', 'xspeed' ) ),
			'ok'   => array( 'good', __( 'OPcache has room', 'xspeed' ), '' ),
		);
		list( $state, $label, $text ) = $texts[ $verdict['state'] ];
		$facts = null === $verdict['percent'] ? '' : sprintf(
			/* translators: 1: percent of OPcache memory used, 2: cached scripts, 3: maximum scripts. */
			__( 'Memory used: %1$s%%. Scripts cached: %2$s of %3$s.', 'xspeed' ),
			number_format_i18n( $verdict['percent'], 1 ),
			number_format_i18n( $verdict['scripts'] ),
			number_format_i18n( $verdict['max_scripts'] )
		);
		return self::result( 'xspeed_oc_opcache', $state, $label, esc_html( trim( $text . ' ' . $facts ) ) );
	}

	/**
	 * Pure OPcache verdict, for the tests.
	 *
	 * @param array<string,mixed>|null $status opcache_get_status( false ).
	 * @return array{state:string,percent:?float,scripts:int,max_scripts:int}
	 */
	public static function opcache_verdict( ?array $status ): array {
		if ( null === $status || empty( $status['opcache_enabled'] ) ) {
			return array( 'state' => 'off', 'percent' => null, 'scripts' => 0, 'max_scripts' => 0 );
		}
		$mem     = (array) ( $status['memory_usage'] ?? array() );
		$used    = (float) ( $mem['used_memory'] ?? 0 ) + (float) ( $mem['wasted_memory'] ?? 0 );
		$total   = $used + (float) ( $mem['free_memory'] ?? 0 );
		$percent = $total > 0 ? round( $used * 100 / $total, 1 ) : 0.0;
		$stats   = (array) ( $status['opcache_statistics'] ?? array() );
		$scripts = (int) ( $stats['num_cached_scripts'] ?? 0 );
		$max     = (int) ( $stats['max_cached_keys'] ?? 0 );
		$full    = ! empty( $status['cache_full'] ) || $percent >= 90 || ( $max > 0 && $scripts >= 0.9 * $max );
		return array( 'state' => $full ? 'full' : 'ok', 'percent' => $percent, 'scripts' => $scripts, 'max_scripts' => $max );
	}

	/** @return array<string,mixed> */
	private static function not_redis( string $test, string $label ): array {
		$oc = Insights::cache();
		if ( null !== $oc && $oc->is_persistent() ) {
			return self::result( $test, 'good', $label, esc_html__( 'This check applies to Redis only.', 'xspeed' ) );
		}
		return self::result(
			$test,
			'recommended',
			$label,
			esc_html__( 'Redis could not be asked, because the object cache is not connected.', 'xspeed' )
		);
	}

	/**
	 * Info tab section. Names what is set, never a password, username or
	 * key prefix.
	 *
	 * @param array<string,array<string,mixed>> $info
	 * @return array<string,array<string,mixed>>
	 */
	public static function debug_information( array $info ): array {
		$info['xspeed-object-cache'] = array(
			'label'  => __( 'xSpeed Object Cache', 'xspeed' ),
			'fields' => self::debug_fields(),
		);
		return $info;
	}

	/** @return array<string,array{label:string,value:string}> */
	public static function debug_fields(): array {
		$detect   = Object_Cache::detect();
		$settings = \XSpeed\Settings_Manager::get( ObjectCacheModule::SLUG );
		$oc       = Insights::cache();
		$yes      = __( 'Yes', 'xspeed' );
		$no       = __( 'No', 'xspeed' );
		$set      = static fn( $v ) => '' !== (string) $v ? __( 'Set', 'xspeed' ) : __( 'Not set', 'xspeed' );

		$dropin = ! $detect['drop_in_installed']
			? __( 'None', 'xspeed' )
			: ( $detect['drop_in_is_ours'] ? 'xSpeed' : ( '' !== $detect['drop_in_label'] ? $detect['drop_in_label'] : __( 'Another plugin', 'xspeed' ) ) );

		$fields = array(
			'dropin'     => array( __( 'Drop-in', 'xspeed' ), $dropin ),
			'current'    => array( __( 'Drop-in current', 'xspeed' ), $detect['drop_in_is_ours'] ? ( Object_Cache::dropin_hash( true ) === Object_Cache::dropin_hash() ? $yes : $no ) : '-' ),
			'connected'  => array( __( 'Connected', 'xspeed' ), ! empty( $detect['persistent'] ) ? $yes : $no ),
			'backend'    => array( __( 'Backend', 'xspeed' ), (string) $detect['backend'] ),
			'client'     => array( __( 'Client', 'xspeed' ), null === $oc ? '-' : $oc->client_name() ),
			'phpredis'   => array( __( 'phpredis version', 'xspeed' ), phpversion( 'redis' ) ?: '-' ),
			'host'       => array( __( 'Host', 'xspeed' ), Object_Cache::without_userinfo( (string) ( $settings['redis_host'] ?? '' ) ) . ':' . (string) ( $settings['redis_port'] ?? '' ) ),
			'database'   => array( __( 'Database', 'xspeed' ), (string) ( $settings['redis_database'] ?? 0 ) ),
			'username'   => array( __( 'Username', 'xspeed' ), $set( $settings['redis_user'] ?? '' ) ),
			'password'   => array( __( 'Password', 'xspeed' ), $set( $settings['redis_password'] ?? '' ) ),
			'prefix'     => array( __( 'Key prefix', 'xspeed' ), '' !== (string) ( $settings['key_prefix'] ?? '' ) ? __( 'Custom', 'xspeed' ) : __( 'Automatic', 'xspeed' ) ),
			'sampling'   => array( __( 'Sampling', 'xspeed' ), Insights::sample_rate() > 0 ? sprintf( '1/%d', Insights::sample_rate() ) : __( 'Off', 'xspeed' ) ),
		);

		$server = Insights::server_info();
		if ( null !== $server ) {
			$m = Insights::memory( $server );
			$fields += array(
				'version' => array( __( 'Redis version', 'xspeed' ), $m['version'] ),
				'memory'  => array( __( 'Memory used', 'xspeed' ), size_format( $m['used'], 1 ) ),
				'max'     => array( __( 'maxmemory', 'xspeed' ), $m['max'] > 0 ? size_format( $m['max'], 1 ) : '0' ),
				'policy'  => array( __( 'maxmemory-policy', 'xspeed' ), $m['policy'] ),
				'evicted' => array( __( 'Evicted keys', 'xspeed' ), (string) $m['evicted'] ),
				'evicted_hour' => array( __( 'Evicted keys, last hour', 'xspeed' ), (string) ( Insights::evictions( Insights::series( 2 ) ?? array(), $m['evicted'] )['per_hour'] ?? '-' ) ),
				'keys'    => array( __( 'Keys in database', 'xspeed' ), null === $m['keys'] ? '-' : (string) $m['keys'] ),
			);
			$summary = Insights::summarize( Insights::series( 6 ) ?? array() );
			$fields['ratio'] = array( __( 'Hit ratio, last 6 hours (sampled)', 'xspeed' ), null === $summary['ratio'] ? '-' : $summary['ratio'] . '%' );
			$fields['commands'] = array( __( 'Redis commands per request (sampled)', 'xspeed' ), null === $summary['commands_per_request'] ? '-' : (string) $summary['commands_per_request'] );
		}

		$last = Insights::recent_flushes( 1 );
		$fields['last_flush'] = array(
			__( 'Last flush', 'xspeed' ),
			$last ? gmdate( 'Y-m-d H:i:s', (int) $last[0]['t'] ) . ' UTC, ' . $last[0]['scope'] . ( '' !== $last[0]['group'] ? ' ' . $last[0]['group'] : '' ) . ', ' . $last[0]['caller'] : '-',
		);

		$out = array();
		foreach ( $fields as $key => $pair ) {
			$out[ $key ] = array(
				'label' => $pair[0],
				'value' => $pair[1],
			);
		}
		return $out;
	}
}
