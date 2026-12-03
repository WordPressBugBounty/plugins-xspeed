<?php
/**
 * Object cache insights: sampled counters, Redis server facts and the
 * flush log. Site Health, the dashboard widget, Query Monitor, the panel
 * and the CLI all read from here, so they report the same numbers. (#937)
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\ObjectCache;

defined( 'ABSPATH' ) || exit;

final class Insights {

	/** Width of one stats bucket, in seconds: one bucket per minute. */
	public const BUCKET = 60;

	/**
	 * Minutes stored in one Redis hash. A sample writes its minute's fields
	 * into the hash for its hour, so a 6-hour chart reads 7 keys, not 360.
	 */
	public const BUCKETS_PER_KEY = 60;

	/**
	 * How long an hour's hash lives after its last sample. Each sample resets
	 * the expiry, and a sample comes at or after the start of its minute, so
	 * a minute stays stored until at least 24 hours after it began. No reader
	 * looks further back than 24 hours, so a day is enough.
	 */
	public const BUCKET_TTL = DAY_IN_SECONDS;

	/** Minutes per point when a chart draws the per-minute buckets. */
	public const CHART_MINUTES = 10;

	/** Default: one request in this many records a sample. */
	public const SAMPLE_RATE = 50;

	/** Flush log option (not autoloaded). */
	public const FLUSH_LOG_OPTION = 'xspeed_oc_flush_log';

	/**
	 * Eviction counter readings taken when an admin screen reads INFO (not
	 * autoloaded). A full Redis evicts the stats buckets first, since
	 * nothing reads them often, so these keep the hourly figure alive.
	 */
	public const EVICTION_READINGS_OPTION = 'xspeed_oc_eviction_readings';

	/** Entries kept per scope (full, group). */
	public const FLUSH_LOG_LIMIT = 10;

	/** Latency above this many milliseconds slows the site, for a Redis on this server. */
	public const LATENCY_WARN_MS = 2.0;

	/** The same for a Redis on another host, where the network adds time. */
	public const LATENCY_WARN_REMOTE_MS = 10.0;

	/** Oldest phpredis we support; older releases miss fixes the drop-in relies on. */
	public const MIN_PHPREDIS = '5.3';

	/** @var array<int,array<string,mixed>> Flushes seen during this request. */
	private static $request_flushes = array();

	/** @var bool */
	private static $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_action( 'xspeed_oc_flushed', array( __CLASS__, 'record_flush' ), 10, 4 );
		add_action( 'shutdown', array( __CLASS__, 'maybe_sample' ), 1000 );
	}

	/** The running drop-in, when it is ours and new enough to report. */
	public static function cache(): ?\XSpeed_Object_Cache {
		$oc = $GLOBALS['wp_object_cache'] ?? null;
		return $oc instanceof \XSpeed_Object_Cache && method_exists( $oc, 'request_stats' ) ? $oc : null;
	}

	/** This request's counters, or null when our drop-in is not running. */
	public static function request(): ?array {
		$oc = self::cache();
		return null === $oc ? null : $oc->request_stats();
	}

	// --- Sampling ---------------------------------------------------------

	/** One in N requests; 0 turns sampling off. */
	public static function sample_rate(): int {
		/**
		 * Filters how many requests share one recorded sample. 50 means
		 * about 2% of requests add their counters to Redis; 0 turns
		 * sampling off.
		 *
		 * @param int $rate One request in this many is sampled.
		 */
		return max( 0, (int) apply_filters( 'xspeed_oc_sample_rate', self::SAMPLE_RATE ) );
	}

	/**
	 * Shutdown: add this request's counters to the current bucket, on about
	 * 2% of requests. The other 98% do nothing but draw a random number, so
	 * a busy site never pays a Redis write per request for its charts.
	 */
	public static function maybe_sample(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		$rate = self::sample_rate();
		if ( 0 === $rate || 1 !== wp_rand( 1, $rate ) ) {
			return;
		}
		$oc = self::cache();
		if ( null === $oc || ! $oc->is_persistent() || ! method_exists( $oc, 'record_sample' ) ) {
			return;
		}
		$minute  = self::bucket( time() );
		$key     = self::key_id( $minute );
		$replies = $oc->record_sample( $key, self::minute_fields( $minute, self::sample_fields( $oc->request_stats() ) ), self::BUCKET_TTL );
		// The first sample of a minute (its `req` counter came back as 1) also
		// stores the server's memory and eviction counter, so the series has
		// them once a minute at most and other requests never send INFO.
		if ( is_array( $replies ) && 1 === (int) ( $replies[0] ?? 0 ) && method_exists( $oc, 'record_gauges' ) ) {
			$gauges = self::gauges( $oc );
			if ( $gauges ) {
				$oc->record_gauges( $key, self::minute_fields( $minute, $gauges ) );
			}
		}
	}

	/**
	 * Memory used and evicted keys, read with INFO memory and INFO stats
	 * (two small sections, not the whole INFO).
	 *
	 * @return array<string,int>
	 */
	private static function gauges( \XSpeed_Object_Cache $oc ): array {
		$replies = $oc->diagnostic_commands( array( array( 'INFO', 'memory' ), array( 'INFO', 'stats' ) ) );
		if ( ! is_array( $replies ) ) {
			return array();
		}
		$info = array();
		foreach ( $replies as $reply ) {
			if ( is_string( $reply ) ) {
				$info += self::parse_info( $reply );
			}
		}
		// When the reading was taken; the bucket's own time is its minute's start.
		$out = array( 'at' => time() );
		if ( isset( $info['used_memory'] ) ) {
			$out['mem'] = (int) $info['used_memory'];
		}
		if ( isset( $info['evicted_keys'] ) ) {
			$out['evicted'] = (int) $info['evicted_keys'];
		}
		return count( $out ) > 1 ? $out : array();
	}

	/**
	 * The fields one sample adds. Pure, for the tests.
	 *
	 * @param array<string,mixed> $stats request_stats().
	 * @return array<string,int>
	 */
	public static function sample_fields( array $stats ): array {
		// `req` stays first: maybe_sample() reads its reply to spot the
		// first sample of a bucket.
		return array(
			'req'    => 1,
			'hits'   => (int) ( $stats['hits'] ?? 0 ),
			'misses' => (int) ( $stats['misses'] ?? 0 ),
			'us'     => (int) round( (float) ( $stats['time'] ?? 0 ) * 1000000 ),
			'calls'  => (int) ( $stats['calls'] ?? 0 ),
			'cmds'   => (int) ( $stats['commands'] ?? 0 ),
		);
	}

	public static function bucket( int $time ): int {
		return intdiv( $time, self::BUCKET );
	}

	/** The Redis hash a minute's fields live in: one per hour. */
	public static function key_id( int $minute ): string {
		return 'h' . intdiv( $minute, self::BUCKETS_PER_KEY );
	}

	/**
	 * Prefix each field with the minute's place in its hour (`17:hits`).
	 * Pure, for the tests.
	 *
	 * @param array<string,int> $fields
	 * @return array<string,int>
	 */
	public static function minute_fields( int $minute, array $fields ): array {
		$slot = $minute % self::BUCKETS_PER_KEY;
		$out  = array();
		foreach ( $fields as $field => $value ) {
			$out[ $slot . ':' . $field ] = $value;
		}
		return $out;
	}

	/**
	 * Split one hour's HGETALL reply (flat or keyed) into a row per minute
	 * that has data, keyed by minute bucket. Pure, for the tests.
	 *
	 * @param array<int|string,mixed> $reply
	 * @return array<int,array<string,mixed>>
	 */
	public static function hour_rows( int $hour, array $reply ): array {
		$fields = array();
		if ( array_keys( $reply ) === range( 0, count( $reply ) - 1 ) ) {
			for ( $i = 0; $i + 1 < count( $reply ); $i += 2 ) {
				$fields[ (string) $reply[ $i ] ] = $reply[ $i + 1 ];
			}
		} else {
			$fields = $reply;
		}
		$by_minute = array();
		foreach ( $fields as $name => $value ) {
			$parts = explode( ':', (string) $name, 2 );
			if ( 2 !== count( $parts ) || '' === $parts[0] || ! ctype_digit( $parts[0] ) || (int) $parts[0] >= self::BUCKETS_PER_KEY ) {
				continue;
			}
			$by_minute[ (int) $parts[0] ][ $parts[1] ] = (int) $value;
		}
		ksort( $by_minute );
		$rows = array();
		foreach ( $by_minute as $slot => $minute_fields ) {
			$minute          = $hour * self::BUCKETS_PER_KEY + $slot;
			$rows[ $minute ] = self::row( $minute * self::BUCKET, $minute_fields );
		}
		return $rows;
	}

	/**
	 * Samples for the last $hours, one row per bucket, oldest first. Empty
	 * buckets read as zeros so a chart keeps its time axis.
	 *
	 * @return array<int,array{t:int,req:int,hits:int,misses:int,us:int,calls:int,cmds:int,mem:?int,evicted:?int,at:?int}>|null Null when Redis cannot be read.
	 */
	public static function series( int $hours = 6 ): ?array {
		$oc = self::cache();
		if ( null === $oc || ! method_exists( $oc, 'diagnostic_commands' ) ) {
			return null;
		}
		$last  = self::bucket( time() );
		$first = $last - (int) ( $hours * HOUR_IN_SECONDS / self::BUCKET ) + 1;
		$hour  = intdiv( $last, self::BUCKETS_PER_KEY );
		$start = intdiv( $first, self::BUCKETS_PER_KEY );

		// Past hours no longer change, so they are read once an hour and
		// kept in the object cache; a dashboard view then reads one cached
		// value and the current hour's hash.
		$cache_key = 'hours:' . $start . ':' . $hour;
		$closed    = wp_cache_get( $cache_key, 'xspeed_oc_insights' );
		$from      = is_array( $closed ) ? $hour : $start;

		$commands = array();
		for ( $h = $from; $h <= $hour; $h++ ) {
			$commands[] = array( 'HGETALL', $oc->stats_key( 'h' . $h ) );
		}
		$replies = $oc->diagnostic_commands( $commands );
		if ( ! is_array( $replies ) ) {
			return null;
		}
		$fresh = array();
		$past  = array();
		foreach ( array_values( $replies ) as $i => $reply ) {
			$rows = self::hour_rows( $from + $i, is_array( $reply ) ? $reply : array() );
			if ( $from + $i < $hour ) {
				$past += $rows;
			} else {
				$fresh = $rows;
			}
		}
		if ( ! is_array( $closed ) ) {
			// Only minutes with data are kept; the rest read back as zeros.
			$closed = $past;
			wp_cache_set( $cache_key, $closed, 'xspeed_oc_insights', HOUR_IN_SECONDS + MINUTE_IN_SECONDS );
		}
		$rows = array();
		for ( $b = $first; $b <= $last; $b++ ) {
			$rows[] = $fresh[ $b ] ?? ( $closed[ $b ] ?? self::row( $b * self::BUCKET, array() ) );
		}
		return $rows;
	}

	/**
	 * One bucket from an HGETALL reply, flat (phpredis rawCommand and our
	 * client) or keyed.
	 *
	 * @param array<int|string,mixed> $reply
	 * @return array{t:int,req:int,hits:int,misses:int,us:int,calls:int,cmds:int,mem:?int,evicted:?int,at:?int}
	 */
	public static function row( int $t, array $reply ): array {
		$fields = array();
		if ( array() === $reply || array_keys( $reply ) === range( 0, count( $reply ) - 1 ) ) {
			for ( $i = 0; $i + 1 < count( $reply ); $i += 2 ) {
				$fields[ (string) $reply[ $i ] ] = (int) $reply[ $i + 1 ];
			}
		} else {
			$fields = array_map( 'intval', $reply );
		}
		return array(
			't'      => $t,
			'req'    => $fields['req'] ?? 0,
			'hits'   => $fields['hits'] ?? 0,
			'misses' => $fields['misses'] ?? 0,
			'us'      => $fields['us'] ?? 0,
			'calls'   => $fields['calls'] ?? 0,
			'cmds'    => $fields['cmds'] ?? 0,
			// Readings, not counters: null when no sample stored one.
			'mem'     => $fields['mem'] ?? null,
			'evicted' => $fields['evicted'] ?? null,
			'at'      => $fields['at'] ?? null,
		);
	}

	/**
	 * Fold per-minute rows into one row per $minutes for a chart: counters
	 * add up, readings keep the last value seen.
	 *
	 * @param array<int,array<string,mixed>> $rows Oldest first.
	 * @return array<int,array<string,mixed>>
	 */
	public static function downsample( array $rows, int $minutes ): array {
		$width = max( 1, $minutes ) * 60;
		$out   = array();
		foreach ( $rows as $row ) {
			$t = intdiv( (int) $row['t'], $width ) * $width;
			if ( ! isset( $out[ $t ] ) ) {
				$out[ $t ] = array( 't' => $t, 'req' => 0, 'hits' => 0, 'misses' => 0, 'us' => 0, 'calls' => 0, 'cmds' => 0, 'mem' => null, 'evicted' => null );
			}
			foreach ( array( 'req', 'hits', 'misses', 'us', 'calls', 'cmds' ) as $k ) {
				$out[ $t ][ $k ] += (int) ( $row[ $k ] ?? 0 );
			}
			foreach ( array( 'mem', 'evicted' ) as $k ) {
				if ( isset( $row[ $k ] ) ) {
					$out[ $t ][ $k ] = (int) $row[ $k ];
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Keys Redis evicted in the last hour, from the eviction counter stored
	 * with the samples and the live counter. The counter is server-wide and
	 * restarts at 0 with Redis, so a drop counts as a restart.
	 *
	 * @param array<int,array<string,mixed>> $rows Oldest first.
	 * @param int|null $current evicted_keys now, from INFO.
	 * @param int      $now     Unix time.
	 * @return array{per_hour:?int,minutes:int} per_hour is null until a reading at least 5 minutes old exists; minutes is how much of the hour the readings cover.
	 */
	public static function evictions_per_hour( array $rows, ?int $current, int $now ): array {
		$readings = array();
		foreach ( $rows as $row ) {
			if ( isset( $row['evicted'] ) && null !== $row['evicted'] ) {
				$readings[] = array( (int) $row['t'], (int) $row['evicted'] );
			}
		}
		if ( null !== $current ) {
			$readings[] = array( $now, $current );
		}
		// The baseline is the reading nearest to an hour ago, at least five
		// minutes old so one noisy minute is not scaled up to an hour.
		$base = null;
		foreach ( $readings as $i => $r ) {
			if ( $r[0] > $now - 300 ) {
				continue;
			}
			if ( null === $base || abs( $r[0] - ( $now - HOUR_IN_SECONDS ) ) < abs( $readings[ $base ][0] - ( $now - HOUR_IN_SECONDS ) ) ) {
				$base = $i;
			}
		}
		if ( null === $base || count( $readings ) < 2 ) {
			return array( 'per_hour' => null, 'minutes' => 0 );
		}
		$delta = 0;
		$prev  = $readings[ $base ][1];
		$last  = $readings[ $base ][0];
		$prev_t = $last;
		for ( $i = $base + 1, $n = count( $readings ); $i < $n; $i++ ) {
			list( $t, $v ) = $readings[ $i ];
			if ( $v < $prev && $t - $prev_t <= 60 ) {
				// A bucket is stamped with the start of its minute, so a reading
				// taken earlier in that minute can sort after it. Not a restart.
				continue;
			}
			$delta += $v >= $prev ? $v - $prev : $v;
			$prev   = $v;
			$prev_t = $t;
			$last   = $t;
		}
		$span = $last - $readings[ $base ][0];
		if ( $span < 300 ) {
			return array( 'per_hour' => null, 'minutes' => 0 );
		}
		// Not scaled up: with less than an hour of readings this is what was
		// seen in that time, so a burst is never multiplied into a rate.
		return array(
			'per_hour' => $delta,
			'minutes'  => intdiv( $span, 60 ),
		);
	}

	/**
	 * Totals over a series. Ratio is null until something was sampled.
	 *
	 * @param array<int,array<string,int>> $rows
	 * @return array{samples:int,hits:int,misses:int,ratio:?float,ms_per_request:?float,calls_per_request:?float,commands_per_request:?float}
	 */
	public static function summarize( array $rows ): array {
		$req = 0;
		$hits = 0;
		$misses = 0;
		$us = 0;
		$calls = 0;
		$cmds = 0;
		foreach ( $rows as $r ) {
			$req    += (int) $r['req'];
			$hits   += (int) $r['hits'];
			$misses += (int) $r['misses'];
			$us     += (int) $r['us'];
			$calls  += (int) $r['calls'];
			$cmds   += (int) ( $r['cmds'] ?? 0 );
		}
		return array(
			'samples'           => $req,
			'hits'              => $hits,
			'misses'            => $misses,
			'ratio'             => self::ratio( $hits, $misses ),
			'ms_per_request'    => $req > 0 ? round( $us / $req / 1000, 2 ) : null,
			'calls_per_request' => $req > 0 ? round( $calls / $req, 1 ) : null,
			'commands_per_request' => $req > 0 ? round( $cmds / $req, 1 ) : null,
		);
	}

	/** Hit ratio in percent with one decimal, or null with no lookups. */
	public static function ratio( int $hits, int $misses ): ?float {
		$total = $hits + $misses;
		return $total > 0 ? round( $hits * 100 / $total, 1 ) : null;
	}

	/**
	 * Evictions in the last hour from the sampled bucket readings plus the
	 * readings admin screens stored, then store this reading too (at most
	 * one every 10 minutes, kept for 2 hours). Admin screens only.
	 *
	 * @param array<int,array<string,mixed>> $rows series() rows.
	 * @return array{per_hour:?int,minutes:int}
	 */
	public static function evictions( array $rows, int $current ): array {
		$now      = time();
		$stored   = get_option( self::EVICTION_READINGS_OPTION, array() );
		$stored   = is_array( $stored ) ? array_values( array_filter( $stored, static fn( $r ) => is_array( $r ) && isset( $r['t'], $r['evicted'] ) && (int) $r['t'] > $now - 2 * HOUR_IN_SECONDS ) ) : array();
		$readings = array();
		foreach ( array_merge( $rows, $stored ) as $r ) {
			$at = (int) ( $r['at'] ?? $r['t'] );
			if ( isset( $r['evicted'] ) && null !== $r['evicted'] && $at <= $now ) {
				$readings[] = array( 't' => $at, 'evicted' => (int) $r['evicted'] );
			}
		}
		usort( $readings, static fn( $a, $b ) => $a['t'] <=> $b['t'] );
		$result = self::evictions_per_hour( $readings, $current, $now );

		$last = end( $stored );
		if ( false === $last || (int) $last['t'] <= $now - 600 ) {
			$stored[] = array( 't' => $now, 'evicted' => $current );
			update_option( self::EVICTION_READINGS_OPTION, array_slice( $stored, -12 ), false );
		}
		return $result;
	}

	// --- Redis server facts -----------------------------------------------

	/**
	 * INFO from the live connection, with the key count of this site's
	 * database as `dbsize`.
	 *
	 * @return array<string,string>|null Null when Redis cannot be read.
	 */
	public static function server_info(): ?array {
		$oc = self::cache();
		if ( null === $oc || ! method_exists( $oc, 'diagnostic_commands' ) ) {
			return null;
		}
		$replies = $oc->diagnostic_commands( array( array( 'INFO' ) ) );
		if ( ! is_array( $replies ) || ! is_string( $replies[0] ?? null ) ) {
			return null;
		}
		$info           = self::parse_info( $replies[0] );
		$db             = function_exists( 'xspeed_oc_config' ) ? (int) xspeed_oc_config( 'database', 0 ) : 0;
		$info['dbsize'] = self::keyspace_keys( $info, $db );
		return $info;
	}

	/**
	 * Keys in one database, from INFO's Keyspace section (`db0:keys=12,...`),
	 * so the screens need no DBSIZE. An empty database has no line: 0 keys.
	 * Empty string when the reply has no Keyspace section at all. Pure.
	 *
	 * @param array<string,string> $info parse_info() output.
	 */
	public static function keyspace_keys( array $info, int $db ): string {
		if ( isset( $info[ 'db' . $db ] ) ) {
			return preg_match( '/(?:^|,)keys=(\d+)/', $info[ 'db' . $db ], $m ) ? $m[1] : '';
		}
		// Keyspace lines only exist for databases that hold keys.
		return isset( $info['redis_version'] ) ? '0' : '';
	}

	/**
	 * Parse an INFO reply into key => value.
	 *
	 * @return array<string,string>
	 */
	public static function parse_info( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/\r?\n/', $raw ) ?: array() as $line ) {
			if ( '' === $line || '#' === $line[0] || false === strpos( $line, ':' ) ) {
				continue;
			}
			list( $k, $v ) = explode( ':', $line, 2 );
			$out[ trim( $k ) ] = trim( $v );
		}
		return $out;
	}

	/**
	 * What INFO says about memory, in the words the screens use.
	 *
	 * @param array<string,string> $info
	 * @return array{used:int,max:int,policy:string,percent:?float,evicted:int,version:string,keys:?int}
	 */
	public static function memory( array $info ): array {
		$used = (int) ( $info['used_memory'] ?? 0 );
		$max  = (int) ( $info['maxmemory'] ?? 0 );
		return array(
			'used'    => $used,
			'max'     => $max,
			'policy'  => (string) ( $info['maxmemory_policy'] ?? '' ),
			'percent' => $max > 0 ? round( $used * 100 / $max, 1 ) : null,
			'evicted' => (int) ( $info['evicted_keys'] ?? 0 ),
			'version' => (string) ( $info['redis_version'] ?? '' ),
			'keys'    => '' !== ( $info['dbsize'] ?? '' ) ? (int) $info['dbsize'] : null,
		);
	}

	/**
	 * The eviction verdict. Pure, for the tests and for every screen.
	 *
	 * noeviction makes Redis refuse writes once full, and with no limit it
	 * grows until the host kills it. A volatile-* policy only evicts keys
	 * with a TTL, and the drop-in stores most values without one, so it
	 * behaves like noeviction for this site.
	 *
	 * Keys evicted in the last hour mean Redis is full and dropping values
	 * the site still uses.
	 *
	 * @param array{max:int,policy:string,percent:?float} $memory
	 * @param int|null $per_hour Keys evicted in the last hour, null when not known.
	 * @return array{status:string,problems:string[]}
	 */
	public static function eviction_verdict( array $memory, ?int $per_hour = null ): array {
		$problems = array();
		if ( 0 === (int) $memory['max'] ) {
			$problems[] = 'no_maxmemory';
		}
		$policy = (string) $memory['policy'];
		if ( 'noeviction' === $policy ) {
			$problems[] = 'noeviction';
		} elseif ( 0 === strpos( $policy, 'volatile-' ) ) {
			$problems[] = 'volatile';
		}
		if ( null !== $memory['percent'] && $memory['percent'] >= 90 ) {
			$problems[] = 'nearly_full';
		}
		if ( null !== $per_hour && $per_hour > 0 ) {
			$problems[] = 'evicting';
		}
		return array(
			'status'   => $problems ? 'recommended' : 'good',
			'problems' => $problems,
		);
	}

	/**
	 * Time five PINGs on the live connection.
	 *
	 * @return array{median:float,p95:float,samples:float[]}|null Milliseconds.
	 */
	public static function latency( int $pings = 5 ): ?array {
		$oc = self::cache();
		if ( null === $oc || ! method_exists( $oc, 'diagnostic_commands' ) ) {
			return null;
		}
		$samples = array();
		for ( $i = 0; $i < $pings; $i++ ) {
			$start = microtime( true );
			$reply = $oc->diagnostic_commands( array( array( 'PING' ) ) );
			if ( ! is_array( $reply ) ) {
				return null;
			}
			$samples[] = ( microtime( true ) - $start ) * 1000;
		}
		return self::latency_stats( $samples );
	}

	/**
	 * @param float[] $samples Milliseconds.
	 * @return array{median:float,p95:float,samples:float[]}
	 */
	public static function latency_stats( array $samples ): array {
		sort( $samples );
		$n = count( $samples );
		if ( 0 === $n ) {
			return array( 'median' => 0.0, 'p95' => 0.0, 'samples' => array() );
		}
		$median = 1 === $n % 2 ? $samples[ intdiv( $n, 2 ) ] : ( $samples[ $n / 2 - 1 ] + $samples[ $n / 2 ] ) / 2;
		$p95    = $samples[ min( $n - 1, (int) ceil( 0.95 * $n ) - 1 ) ];
		return array(
			'median'  => round( $median, 3 ),
			'p95'     => round( $p95, 3 ),
			'samples' => array_map( static fn( $s ) => round( $s, 3 ), $samples ),
		);
	}

	/**
	 * Whether Redis runs on this server: a Unix socket, localhost or a
	 * loopback address. Anything else crosses a network.
	 */
	public static function is_local_host( string $host ): bool {
		$host = strtolower( trim( $host ) );
		if ( '' === $host || 'localhost' === $host || '/' === $host[0] || 0 === strpos( $host, 'unix:' ) ) {
			return true;
		}
		$host = trim( $host, '[]' );
		return '::1' === $host || 1 === preg_match( '/\A127\.\d{1,3}\.\d{1,3}\.\d{1,3}\z/', $host );
	}

	/** The Redis host the settings name. */
	public static function redis_host(): string {
		$settings = \XSpeed\Settings_Manager::get( ObjectCacheModule::SLUG );
		return (string) ( $settings['redis_host'] ?? '' );
	}

	public static function latency_warn_ms( ?bool $local = null ): float {
		$local = $local ?? self::is_local_host( self::redis_host() );
		/**
		 * Filters the Redis round-trip time, in milliseconds, above which
		 * Site Health warns that the object cache slows the site.
		 *
		 * @param float $ms    2 for a Redis on this server, 10 for one on another host.
		 * @param bool  $local True for a Unix socket, localhost or a loopback address.
		 */
		return (float) apply_filters( 'xspeed_oc_latency_warn_ms', $local ? self::LATENCY_WARN_MS : self::LATENCY_WARN_REMOTE_MS, $local );
	}

	/** Above the threshold is slow; at it is not. */
	public static function latency_is_slow( float $p95, float $warn ): bool {
		return $p95 > $warn;
	}

	/**
	 * Client verdict. Pure, for the tests.
	 *
	 * @param string $client          client_name(): phpredis|builtin|...
	 * @param string $phpredis        phpversion( 'redis' ), '' when not loaded.
	 * @param string $builtin_file    File the bundled client class came from, '' when not loaded.
	 * @param string $our_file        This plugin's copy of that file.
	 * @param bool   $builtin_matches True when the loaded file has the same content as ours.
	 * @return array{status:string,problems:string[]}
	 */
	public static function client_verdict( string $client, string $phpredis, string $builtin_file, string $our_file, bool $builtin_matches ): array {
		$problems = array();
		if ( 'phpredis' === $client && '' !== $phpredis && version_compare( $phpredis, self::MIN_PHPREDIS, '<' ) ) {
			$problems[] = 'old_phpredis';
		}
		if ( 'builtin' === $client && '' !== $builtin_file && wp_normalize_path( $builtin_file ) !== wp_normalize_path( $our_file ) && ! $builtin_matches ) {
			$problems[] = 'foreign_builtin';
		}
		return array(
			'status'   => $problems ? 'recommended' : 'good',
			'problems' => $problems,
		);
	}

	/**
	 * The live client facts client_verdict() needs.
	 *
	 * @return array{client:string,phpredis:string,builtin_file:string,our_file:string,builtin_matches:bool}
	 */
	public static function client_facts(): array {
		$oc       = self::cache();
		$our_file = XSPEED_DIR . 'includes/class-redis-client.php';
		$loaded   = '';
		if ( class_exists( '\\XSpeed\\Redis_Client', false ) ) {
			$loaded = (string) ( new \ReflectionClass( '\\XSpeed\\Redis_Client' ) )->getFileName();
		}
		$real_loaded = '' !== $loaded ? (string) realpath( $loaded ) : '';
		$real_ours   = (string) realpath( $our_file );
		$matches     = '' === $loaded || $real_loaded === $real_ours
			|| ( is_readable( $loaded ) && is_readable( $our_file ) && hash_file( 'sha256', $loaded ) === hash_file( 'sha256', $our_file ) );
		return array(
			'client'          => null === $oc ? '' : $oc->client_name(),
			'phpredis'        => (string) phpversion( 'redis' ),
			'builtin_file'    => '' !== $real_loaded ? $real_loaded : $loaded,
			'our_file'        => '' !== $real_ours ? $real_ours : $our_file,
			'builtin_matches' => $matches,
		);
	}

	// --- Flush log --------------------------------------------------------

	/**
	 * Listener for the drop-in's `xspeed_oc_flushed` action.
	 *
	 * @param string $scope  full|group.
	 * @param string $group  Group name for a group flush.
	 * @param bool   $ok     What the flush returned.
	 * @param bool   $vetoed True when a pre_ filter stopped it.
	 */
	public static function record_flush( $scope, $group = '', $ok = true, $vetoed = false ): void {
		$now   = microtime( true );
		$entry = array(
			't'      => (int) $now,
			// Sub-second time and a sequence number order flushes made in the
			// same second; `t` alone put a full flush before a later group one.
			'mt'     => $now,
			'seq'    => 0,
			'scope'  => 'group' === $scope ? 'group' : 'full',
			'group'  => (string) $group,
			'ok'     => (bool) $ok,
			'vetoed' => (bool) $vetoed,
			'cause'  => self::cause(),
			'caller' => '',
			'trace'  => array(),
		);
		$found           = self::caller( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 30 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- names the plugin that flushed; no arguments are kept.
		$entry['caller'] = $found['caller'];
		$entry['trace']  = $found['trace'];

		self::$request_flushes[] = $entry;
		self::store_flush( $entry );
	}

	/** @param array<string,mixed> $entry */
	private static function store_flush( array $entry ): void {
		$log          = self::flush_log();
		$log['seq']   = $log['seq'] + 1;
		$entry['seq'] = $log['seq'];
		$key          = $entry['scope'];
		array_unshift( $log[ $key ], $entry );
		$log[ $key ] = array_slice( $log[ $key ], 0, self::FLUSH_LOG_LIMIT );
		update_option( self::FLUSH_LOG_OPTION, $log, false );
	}

	/**
	 * The stored log, newest first per scope.
	 *
	 * @return array{full:array<int,array<string,mixed>>,group:array<int,array<string,mixed>>,seq:int}
	 */
	public static function flush_log(): array {
		$log = get_option( self::FLUSH_LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		return array(
			'full'  => isset( $log['full'] ) && is_array( $log['full'] ) ? array_values( $log['full'] ) : array(),
			'group' => isset( $log['group'] ) && is_array( $log['group'] ) ? array_values( $log['group'] ) : array(),
			'seq'   => (int) ( $log['seq'] ?? 0 ),
		);
	}

	/**
	 * Both scopes in one list, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent_flushes( int $limit = 20 ): array {
		$log = self::flush_log();
		$all = array_merge( $log['full'], $log['group'] );
		usort( $all, array( __CLASS__, 'newer_first' ) );
		return array_slice( $all, 0, $limit );
	}

	/**
	 * Order two log entries newest first: by sub-second time, then by the
	 * sequence number when two entries share a time.
	 *
	 * @param array<string,mixed> $a
	 * @param array<string,mixed> $b
	 */
	public static function newer_first( array $a, array $b ): int {
		$ta = (float) ( $a['mt'] ?? $a['t'] ?? 0 );
		$tb = (float) ( $b['mt'] ?? $b['t'] ?? 0 );
		if ( $ta !== $tb ) {
			return $tb <=> $ta;
		}
		return (int) ( $b['seq'] ?? 0 ) <=> (int) ( $a['seq'] ?? 0 );
	}

	/** @return array<int,array<string,mixed>> */
	public static function request_flushes(): array {
		return self::$request_flushes;
	}

	/**
	 * Where the flush came from: the command or URL path, and the hook that
	 * was running. Query strings and command arguments are dropped, since
	 * they can carry secrets.
	 */
	public static function cause(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$cause = trim( 'WP-CLI: wp ' . implode( ' ', self::cli_command_words() ) );
		} elseif ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			$cause = 'WP-Cron';
		} else {
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
			$uri    = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			$path   = (string) wp_parse_url( $uri, PHP_URL_PATH );
			// A REST call made with ?rest_route= has /index.php as its path.
			$route = defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $GLOBALS['wp']->query_vars['rest_route'] )
				? (string) $GLOBALS['wp']->query_vars['rest_route']
				: '';
			$cause = trim( $method . ' ' . ( '' !== $route ? 'REST ' . $route : $path ) );
		}
		$hook = function_exists( 'current_filter' ) ? (string) current_filter() : '';
		if ( '' !== $hook && 'xspeed_oc_flushed' !== $hook ) {
			$cause .= ' (' . $hook . ')';
		}
		return $cause;
	}

	/**
	 * The words that name the running WP-CLI command, such as
	 * `plugin activate` or `xspeed objcache flush`. A positional argument is
	 * kept only when the command lists it as one of a fixed set of choices
	 * (an action name); plugin slugs, post IDs, file names and option
	 * values are dropped. Flags never reach the positional list.
	 *
	 * @return string[]
	 */
	public static function cli_command_words(): array {
		if ( ! class_exists( '\\WP_CLI' ) || ! method_exists( '\\WP_CLI', 'get_runner' ) || ! method_exists( '\\WP_CLI', 'get_root_command' ) ) {
			return array();
		}
		try {
			$rest    = array_values( (array) \WP_CLI::get_runner()->arguments );
			$command = \WP_CLI::get_root_command();
			$path    = array();
			while ( $rest && is_object( $command ) && method_exists( $command, 'can_have_subcommands' ) && $command->can_have_subcommands() ) {
				$sub = $command->find_subcommand( $rest );
				if ( ! is_object( $sub ) ) {
					break;
				}
				$path[]  = (string) $sub->get_name();
				$command = $sub;
			}
			return array_merge( $path, self::enumerated_positionals( $rest, self::positional_choices( $command ) ) );
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * For each positional in a command's synopsis, its fixed choices, or
	 * null when it takes any value.
	 *
	 * @param object $command A WP-CLI leaf command.
	 * @return array<int,string[]|null>
	 */
	private static function positional_choices( $command ): array {
		if ( ! is_object( $command ) || ! method_exists( $command, 'get_synopsis' ) || ! class_exists( '\\WP_CLI\\SynopsisParser' ) || ! class_exists( '\\WP_CLI\\DocParser' ) ) {
			return array();
		}
		$doc    = array_merge(
			array( method_exists( $command, 'get_shortdesc' ) ? (string) $command->get_shortdesc() : '', '' ),
			explode( "\n", method_exists( $command, 'get_longdesc' ) ? (string) $command->get_longdesc() : '' )
		);
		$parser = new \WP_CLI\DocParser( "/**\n* " . implode( "\n* ", $doc ) . "\n*/" );
		$out    = array();
		foreach ( \WP_CLI\SynopsisParser::parse( (string) $command->get_synopsis() ) as $spec ) {
			if ( 'positional' !== ( $spec['type'] ?? '' ) ) {
				continue;
			}
			$args  = $parser->get_arg_args( (string) $spec['name'] );
			$out[] = is_array( $args ) && isset( $args['options'] ) && is_array( $args['options'] ) && empty( $spec['repeating'] )
				? array_map( 'strval', $args['options'] )
				: null;
		}
		return $out;
	}

	/**
	 * Keep the leading positionals that are one of their fixed choices and
	 * stop at the first free value. Pure, for the tests.
	 *
	 * @param array<int,mixed>          $args    Positionals after the command words.
	 * @param array<int,string[]|null>  $choices positional_choices().
	 * @return string[]
	 */
	public static function enumerated_positionals( array $args, array $choices ): array {
		$out = array();
		foreach ( array_values( $args ) as $i => $arg ) {
			if ( ! is_string( $arg ) || ! isset( $choices[ $i ] ) || ! in_array( $arg, $choices[ $i ], true ) ) {
				break;
			}
			$out[] = $arg;
		}
		return $out;
	}

	/**
	 * Name the code that asked for the flush: the first frame outside the
	 * cache layer and the hook machinery, as a plugin, theme, core or
	 * WP-CLI, plus up to three frames as `function (file:line)`.
	 *
	 * @param array<int,array<string,mixed>> $frames debug_backtrace() output.
	 * @return array{caller:string,trace:string[]}
	 */
	public static function caller( array $frames ): array {
		$skip = array(
			wp_normalize_path( __FILE__ ),
			wp_normalize_path( WP_CONTENT_DIR . '/object-cache.php' ),
			wp_normalize_path( ABSPATH . WPINC . '/class-wp-hook.php' ),
			wp_normalize_path( ABSPATH . WPINC . '/plugin.php' ),
			wp_normalize_path( ABSPATH . WPINC . '/cache.php' ),
			wp_normalize_path( ABSPATH . WPINC . '/cache-compat.php' ),
		);
		$caller = '';
		$trace  = array();
		foreach ( $frames as $frame ) {
			$file = isset( $frame['file'] ) ? wp_normalize_path( (string) $frame['file'] ) : '';
			if ( '' === $file || in_array( $file, $skip, true ) ) {
				continue;
			}
			if ( '' === $caller ) {
				$caller = self::owner_of( $file );
			}
			if ( count( $trace ) < 3 ) {
				$fn      = (string) ( $frame['function'] ?? '' );
				$class   = isset( $frame['class'] ) ? (string) $frame['class'] . (string) ( $frame['type'] ?? '::' ) : '';
				$trace[] = sprintf( '%s%s() %s:%d', $class, $fn, self::relative( $file ), (int) ( $frame['line'] ?? 0 ) );
			}
		}
		return array(
			'caller' => '' === $caller ? 'unknown' : $caller,
			'trace'  => $trace,
		);
	}

	/**
	 * Who a file belongs to, in a few words. A plugin is named by its
	 * Plugin Name header.
	 */
	public static function owner_of( string $file ): string {
		$file  = wp_normalize_path( $file );
		$real  = @realpath( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir can warn; false is handled.
		$paths = array_unique( array_filter( array( $file, false === $real ? '' : wp_normalize_path( $real ) ) ) );
		foreach ( $paths as $path ) {
			foreach ( self::plugin_roots() as $root => $plugin ) {
				if ( 0 === strpos( $path, $root ) ) {
					return 'plugin: ' . self::plugin_name( $plugin );
				}
			}
		}
		foreach ( $paths as $path ) {
			foreach ( self::owner_dirs() as $dir => $kind ) {
				if ( 0 === strpos( $path, $dir ) ) {
					$rest = substr( $path, strlen( $dir ) );
					$slug = strtok( $rest, '/' );
					$slug = false === $slug || '' === $slug ? $rest : $slug;
					return $kind . ': ' . ( 'plugin' === $kind ? self::plugin_name( $slug ) : $slug );
				}
			}
		}
		if ( false !== strpos( $file, '/wp-cli/' ) || false !== strpos( $file, 'wp-cli.phar' ) ) {
			return 'WP-CLI';
		}
		$abs = trailingslashit( wp_normalize_path( ABSPATH ) );
		if ( 0 === strpos( $file, $abs . 'wp-includes/' ) || 0 === strpos( $file, $abs . 'wp-admin/' ) ) {
			return 'WordPress core';
		}
		return self::relative( $file );
	}

	/** @var array<string,string>|null Plugin folder (real and as WordPress sees it) => plugin slug. */
	private static $plugin_roots = null;

	/**
	 * Each active plugin's folder, both the path WordPress uses and the
	 * real path behind a symlink, so a frame from a symlinked plugin (PHP
	 * reports the real path) still maps to its plugin. Longest first.
	 *
	 * @return array<string,string>
	 */
	private static function plugin_roots(): array {
		if ( null !== self::$plugin_roots ) {
			return self::$plugin_roots;
		}
		$roots = array();
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$plugins = (array) get_option( 'active_plugins', array() );
			if ( function_exists( 'is_multisite' ) && is_multisite() ) {
				$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
			}
			foreach ( $plugins as $basename ) {
				$slug = strtok( (string) $basename, '/' );
				if ( false === $slug || $slug === $basename ) {
					continue; // A single-file plugin has no folder of its own.
				}
				$dir = wp_normalize_path( WP_PLUGIN_DIR . '/' . $slug );
				$roots[ trailingslashit( $dir ) ] = $slug;
				$real = @realpath( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir can warn; false is handled.
				if ( false !== $real ) {
					$roots[ trailingslashit( wp_normalize_path( $real ) ) ] = $slug;
				}
			}
			// WordPress's own map from a symlinked plugin's real folder to its
			// folder under plugins/ (wp_register_plugin_realpath()).
			foreach ( (array) ( $GLOBALS['wp_plugin_paths'] ?? array() ) as $logical => $real ) {
				$slug = basename( (string) $logical );
				$roots[ trailingslashit( wp_normalize_path( (string) $real ) ) ]    = $slug;
				$roots[ trailingslashit( wp_normalize_path( (string) $logical ) ) ] = $slug;
			}
		}
		uksort( $roots, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
		self::$plugin_roots = $roots;
		return $roots;
	}

	/**
	 * The plugins, mu-plugins and themes folders, as configured and as
	 * real paths, mapped to the kind of code they hold.
	 *
	 * @return array<string,string>
	 */
	private static function owner_dirs(): array {
		$dirs = array(
			'plugin'    => defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '',
			'mu-plugin' => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '',
			'theme'     => function_exists( 'get_theme_root' ) ? (string) get_theme_root() : '',
		);
		$out = array();
		foreach ( $dirs as $kind => $dir ) {
			if ( '' === $dir ) {
				continue;
			}
			$out[ trailingslashit( wp_normalize_path( $dir ) ) ] = $kind;
			$real = @realpath( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir can warn; false is handled.
			if ( false !== $real ) {
				$out[ trailingslashit( wp_normalize_path( $real ) ) ] = $kind;
			}
		}
		return $out;
	}

	/** @var array<string,string> */
	private static $plugin_names = array();

	/**
	 * A plugin's Plugin Name header, read from its main file in the active
	 * list, or the folder name when there is none.
	 */
	private static function plugin_name( string $slug ): string {
		if ( isset( self::$plugin_names[ $slug ] ) ) {
			return self::$plugin_names[ $slug ];
		}
		$name = $slug;
		if ( defined( 'WP_PLUGIN_DIR' ) && function_exists( 'get_file_data' ) ) {
			foreach ( (array) get_option( 'active_plugins', array() ) as $basename ) {
				if ( 0 === strpos( (string) $basename, $slug . '/' ) ) {
					$data = get_file_data( WP_PLUGIN_DIR . '/' . $basename, array( 'Name' => 'Plugin Name' ) );
					if ( '' !== trim( (string) ( $data['Name'] ?? '' ) ) ) {
						$name = trim( (string) $data['Name'] );
					}
					break;
				}
			}
		}
		self::$plugin_names[ $slug ] = $name;
		return $name;
	}

	/** Forget the cached plugin folders and names, for the tests. */
	public static function reset_plugin_cache(): void {
		self::$plugin_roots = null;
		self::$plugin_names = array();
	}

	private static function relative( string $file ): string {
		$abs = trailingslashit( wp_normalize_path( ABSPATH ) );
		return 0 === strpos( $file, $abs ) ? substr( $file, strlen( $abs ) ) : basename( $file );
	}

	// --- One snapshot for every screen ------------------------------------

	/**
	 * Everything the widget, panel and CLI show, in one array. Reads Redis
	 * (INFO and HGETALL of the last hours), so call it on admin
	 * screens only.
	 *
	 * @return array<string,mixed>
	 */
	public static function snapshot( int $hours = 6 ): array {
		// Both options are read below; one lookup loads them together.
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( array( self::FLUSH_LOG_OPTION, self::EVICTION_READINGS_OPTION ) );
		}
		$oc     = self::cache();
		$stats  = null === $oc ? null : $oc->stats();
		$series = self::series( $hours );
		$info   = self::server_info();
		$memory = null === $info ? null : self::memory( $info );
		return array(
			'running'    => null !== $oc,
			'persistent' => null !== $oc && $oc->is_persistent(),
			'backend'    => is_array( $stats ) ? (string) $stats['backend'] : '',
			'client'     => null === $oc ? '' : $oc->client_name(),
			'hours'      => $hours,
			'series'     => $series ?? array(),
			'summary'    => self::summarize( $series ?? array() ),
			'chart'      => self::downsample( $series ?? array(), self::CHART_MINUTES ),
			'memory'     => $memory,
			'evictions'  => null === $memory ? array( 'per_hour' => null, 'minutes' => 0 ) : self::evictions( $series ?? array(), (int) $memory['evicted'] ),
			'flushes'     => self::recent_flushes( 10 ),
			'sample_rate' => self::sample_rate(),
		);
	}
}
