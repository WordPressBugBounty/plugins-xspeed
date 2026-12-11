<?php
/**
 * Redis_Topology: how the object cache reaches Redis when it is more than one
 * server, or when it needs TLS.
 *
 * The drop-in loads before WordPress and before the plugin's autoloader, so
 * this class uses no WordPress function. The drop-in requires it only when a
 * site configures TLS, Sentinel, replication or Cluster; a single server over
 * TCP or a socket never loads it. The admin half (Test connection, purge,
 * reclaim) and the settings panel use the same methods, so the panel and the
 * runtime cannot disagree on what a setting means.
 *
 * Every mode ends in one primary connection, so the drop-in's pipelines, its
 * generation counter and its flush stay the same in every mode:
 *
 * - standalone: the configured host.
 * - replication: the configured host is the primary; reads go to a replica
 *   until the request writes.
 * - sentinel: the sentinels name the primary.
 * - cluster: the site's keys share one hash slot (the salt is a hash tag),
 *   so the primary is the node that owns that slot.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Redis_Topology {

	/** Topologies the drop-in knows. */
	const MODES = array( 'standalone', 'replication', 'sentinel', 'cluster' );

	/** Redis clients a site can ask for. `auto` is phpredis when loaded, the bundled client otherwise. */
	const CLIENTS = array( 'auto', 'phpredis', 'relay', 'builtin' );

	/** Most servers one setting may list. */
	const MAX_SERVERS = 16;

	/** Seconds a discovered primary is reused before the sentinels or the cluster are asked again. */
	const DISCOVERY_TTL = 30;

	// --- Constant readers --------------------------------------------------
	// Settings_Manager calls these through a field's `constant_reader`, and the
	// drop-in through xspeed_oc_config(), so both turn a host's define into the
	// same setting value.

	/**
	 * Topology named by a constant. WP_REDIS_CLUSTER, WP_REDIS_SENTINEL and
	 * WP_REDIS_SERVERS are Redis Object Cache's names; defining one is how a
	 * site says which topology it runs.
	 *
	 * @param string $constant Constant name.
	 * @param mixed  $value    Its value.
	 * @return string One of MODES.
	 */
	public static function read_topology( string $constant, $value ): string {
		switch ( $constant ) {
			case 'WP_REDIS_CLUSTER':
				return 'cluster';
			case 'WP_REDIS_SENTINEL':
				return 'sentinel';
			case 'WP_REDIS_SERVERS':
				return 'replication';
		}
		$mode = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		return in_array( $mode, self::MODES, true ) ? $mode : 'standalone';
	}

	/**
	 * Server list named by a constant, one `host:port` or URL per line.
	 *
	 * @param string $constant Constant name.
	 * @param mixed  $value    A string, or Redis Object Cache's array of URLs.
	 * @return string
	 */
	public static function read_servers( string $constant, $value ): string {
		unset( $constant );
		if ( is_array( $value ) ) {
			$lines = array();
			foreach ( $value as $entry ) {
				if ( is_string( $entry ) && '' !== trim( $entry ) ) {
					$lines[] = trim( $entry );
				}
			}
			return implode( "\n", $lines );
		}
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Sentinel service name. A string WP_REDIS_SENTINEL names the service.
	 *
	 * @param string $constant Constant name.
	 * @param mixed  $value    Its value.
	 * @return string
	 */
	public static function read_service( string $constant, $value ): string {
		unset( $constant );
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Scheme named by a constant: `tls` or `tcp`. Redis Object Cache compares
	 * WP_REDIS_SCHEME without case, so `TLS` is TLS here too. `unix` reads as
	 * tcp: a socket is decided by the host being a path.
	 *
	 * @param string $constant Constant name.
	 * @param mixed  $value    Its value.
	 * @return string
	 */
	public static function read_scheme( string $constant, $value ): string {
		unset( $constant );
		return is_string( $value ) && in_array( strtolower( trim( $value ) ), array( 'tls', 'rediss', 'ssl' ), true ) ? 'tls' : 'tcp';
	}

	/**
	 * Client named by a constant. Redis Object Cache's `pecl` is phpredis;
	 * its `predis` and `credis` have no counterpart here and read as auto.
	 *
	 * @param string $constant Constant name.
	 * @param mixed  $value    Its value.
	 * @return string One of CLIENTS.
	 */
	public static function read_client( string $constant, $value ): string {
		unset( $constant );
		$name = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		if ( 'pecl' === $name ) {
			return 'phpredis';
		}
		return in_array( $name, self::CLIENTS, true ) ? $name : 'auto';
	}

	/**
	 * The serializer a constant asks for: `igbinary` or `php`.
	 * WP_REDIS_IGBINARY is Redis Object Cache's flag, true for igbinary.
	 *
	 * @param string $constant Constant name.
	 * @param mixed  $value    Its value.
	 * @return string
	 */
	public static function read_serializer( string $constant, $value ): string {
		if ( 'WP_REDIS_IGBINARY' === $constant ) {
			$on = is_string( $value ) ? ! in_array( strtolower( trim( $value ) ), array( '', '0', 'false', 'no', 'off' ), true ) : (bool) $value;
			return $on ? 'igbinary' : 'php';
		}
		return is_string( $value ) && 'igbinary' === strtolower( trim( $value ) ) ? 'igbinary' : 'php';
	}

	/**
	 * Whether to verify the server's certificate. WP_REDIS_SSL_CONTEXT is a
	 * stream context array; its verify_peer answers.
	 *
	 * @param string $constant Constant name.
	 * @param mixed  $value    Its value.
	 * @return bool
	 */
	public static function read_tls_verify( string $constant, $value ): bool {
		if ( 'WP_REDIS_SSL_CONTEXT' === $constant ) {
			return ! is_array( $value ) || ! array_key_exists( 'verify_peer', $value ) || (bool) $value['verify_peer'];
		}
		return is_string( $value ) ? ! in_array( strtolower( trim( $value ) ), array( '', '0', 'false', 'no', 'off' ), true ) : (bool) $value;
	}

	/** CA file, from XSPEED_OC_TLS_CA or WP_REDIS_SSL_CONTEXT['cafile']. */
	public static function read_tls_ca( string $constant, $value ): string {
		return self::context_part( $constant, $value, 'cafile' );
	}

	/** Client certificate, from XSPEED_OC_TLS_CERT or WP_REDIS_SSL_CONTEXT['local_cert']. */
	public static function read_tls_cert( string $constant, $value ): string {
		return self::context_part( $constant, $value, 'local_cert' );
	}

	/** Client key, from XSPEED_OC_TLS_KEY or WP_REDIS_SSL_CONTEXT['local_pk']. */
	public static function read_tls_key( string $constant, $value ): string {
		return self::context_part( $constant, $value, 'local_pk' );
	}

	/** @param mixed $value */
	private static function context_part( string $constant, $value, string $part ): string {
		if ( 'WP_REDIS_SSL_CONTEXT' === $constant ) {
			return is_array( $value ) && isset( $value[ $part ] ) && is_string( $value[ $part ] ) ? $value[ $part ] : '';
		}
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	// --- Parsing -------------------------------------------------------------

	/**
	 * Whether a connection uses TLS: the scheme setting says so, or the host
	 * is written as `tls://` or `rediss://`.
	 */
	public static function is_tls( string $scheme, string $host ): bool {
		return 'tls' === strtolower( $scheme ) || 1 === preg_match( '#^(tls|rediss|ssl)://#i', trim( $host ) );
	}

	/** A host without a `tcp://`, `tls://`, `redis://` or `rediss://` prefix. */
	public static function bare_host( string $host ): string {
		return (string) preg_replace( '#^(tcp|tls|ssl|redis|rediss)://#i', '', trim( $host ) );
	}

	/**
	 * Parse a server list into nodes.
	 *
	 * Accepts one entry per line or comma, or an array, each written as
	 * `host:port`, `host`, `[ipv6]:port` or a URL such as
	 * `tls://10.0.0.5:6380?role=master` (Redis Object Cache's form).
	 *
	 * @param mixed $value        String or array.
	 * @param int   $default_port Port for an entry that names none.
	 * @return array<int,array{host:string,port:int,tls:bool,role:string}>
	 */
	public static function parse_servers( $value, int $default_port ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$nodes = array();
		foreach ( $value as $entry ) {
			if ( count( $nodes ) >= self::MAX_SERVERS ) {
				break;
			}
			$node = is_array( $entry ) ? self::array_node( $entry, $default_port ) : self::string_node( is_scalar( $entry ) ? (string) $entry : '', $default_port );
			if ( null !== $node ) {
				$nodes[] = $node;
			}
		}
		return $nodes;
	}

	/** @return array{host:string,port:int,tls:bool,role:string}|null */
	private static function array_node( array $entry, int $default_port ): ?array {
		$host = isset( $entry['host'] ) && is_string( $entry['host'] ) ? trim( $entry['host'] ) : '';
		if ( '' === $host ) {
			return null;
		}
		$node = self::string_node( $host, $default_port );
		if ( null === $node ) {
			return null;
		}
		if ( isset( $entry['port'] ) && (int) $entry['port'] > 0 && (int) $entry['port'] < 65536 ) {
			$node['port'] = (int) $entry['port'];
		}
		if ( isset( $entry['scheme'] ) && is_string( $entry['scheme'] ) && self::is_tls( $entry['scheme'], '' ) ) {
			$node['tls'] = true;
		}
		if ( isset( $entry['role'] ) && is_string( $entry['role'] ) ) {
			$node['role'] = self::role( $entry['role'] );
		}
		return $node;
	}

	/** @return array{host:string,port:int,tls:bool,role:string}|null */
	private static function string_node( string $entry, int $default_port ): ?array {
		$entry = trim( $entry );
		if ( '' === $entry ) {
			return null;
		}
		$tls  = self::is_tls( '', $entry );
		$role = '';
		if ( false === strpos( $entry, '://' ) ) {
			$entry = 'tcp://' . $entry;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- runs before WordPress loads.
		$parts = parse_url( $entry );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ( isset( $parts['path'] ) && '' !== trim( $parts['path'], '/' ) ) ) {
			return null;
		}
		$host = trim( (string) $parts['host'], '[]' );
		if ( '' === $host || 1 !== preg_match( '/\A[A-Za-z0-9.\-_:%]+\z/', $host ) ) {
			return null;
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : $default_port;
		if ( $port < 1 || $port > 65535 ) {
			return null;
		}
		if ( isset( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $query );
			if ( isset( $query['role'] ) && is_string( $query['role'] ) ) {
				$role = self::role( $query['role'] );
			}
		}
		return array(
			'host' => $host,
			'port' => $port,
			'tls'  => $tls,
			'role' => $role,
		);
	}

	/** `master` and `primary` both name the primary; anything else is a replica. */
	private static function role( string $role ): string {
		$role = strtolower( trim( $role ) );
		if ( '' === $role ) {
			return '';
		}
		return in_array( $role, array( 'master', 'primary' ), true ) ? 'primary' : 'replica';
	}

	/**
	 * Split a replication list into its primary and replicas. An entry marked
	 * `role=master` (or `primary`) is the primary; without one, the
	 * configured host is.
	 *
	 * @param array<int,array{host:string,port:int,tls:bool,role:string}> $nodes   Parsed servers.
	 * @param array{host:string,port:int,tls:bool,role:string}            $primary The configured host.
	 * @return array{primary:array,replicas:array}
	 */
	public static function split_replication( array $nodes, array $primary ): array {
		foreach ( $nodes as $i => $node ) {
			if ( 'primary' === $node['role'] ) {
				$primary = $node;
				unset( $nodes[ $i ] );
				break;
			}
		}
		$replicas = array();
		foreach ( $nodes as $node ) {
			if ( $node['host'] === $primary['host'] && $node['port'] === $primary['port'] ) {
				continue;
			}
			$replicas[] = $node;
		}
		return array(
			'primary'  => $primary,
			'replicas' => $replicas,
		);
	}

	/**
	 * SSL stream context options for a TLS connection.
	 *
	 * A WP_REDIS_SSL_CONTEXT array is the base, so options this cache has no
	 * field for (ciphers, peer_name) still apply. Peer verification is on
	 * unless a setting turns it off.
	 *
	 * @param bool   $verify Verify the certificate and its name.
	 * @param string $ca     CA file, '' for the system store.
	 * @param string $cert   Client certificate, '' for none.
	 * @param string $key    Client key, '' for the one inside $cert.
	 * @param mixed  $base   WP_REDIS_SSL_CONTEXT, when defined.
	 * @return array<string,mixed>
	 */
	public static function tls_context( bool $verify, string $ca, string $cert, string $key, $base = null ): array {
		$ctx                     = is_array( $base ) ? $base : array();
		$ctx['verify_peer']      = $verify;
		$ctx['verify_peer_name'] = $verify;
		foreach ( array( 'cafile' => $ca, 'local_cert' => $cert, 'local_pk' => $key ) as $name => $path ) {
			if ( '' !== $path ) {
				$ctx[ $name ] = $path;
			}
		}
		return $ctx;
	}

	// --- Cluster -------------------------------------------------------------

	/**
	 * The salt as a hash tag, so every key and the generation counter of a
	 * site land in one slot. A multi-key MGET across slots is an error on a
	 * cluster, and the drop-in reads the counter in the same MGET as the
	 * values. Braces inside the salt are dropped so the tag is the whole salt.
	 */
	public static function cluster_salt( string $salt ): string {
		$tag = str_replace( array( '{', '}' ), '', $salt );
		return '{' . ( '' === $tag ? 'xspeed' : $tag ) . '}';
	}

	/** Cluster slot of a key, as Redis computes it (CRC16-XMODEM of the hash tag, mod 16384). */
	public static function slot( string $key ): int {
		$open = strpos( $key, '{' );
		if ( false !== $open ) {
			$close = strpos( $key, '}', $open + 1 );
			if ( false !== $close && $close > $open + 1 ) {
				$key = substr( $key, $open + 1, $close - $open - 1 );
			}
		}
		return self::crc16( $key ) & 16383;
	}

	/** CRC16-XMODEM, the checksum Redis Cluster uses for key slots. */
	public static function crc16( string $data ): int {
		$crc = 0;
		$len = strlen( $data );
		for ( $i = 0; $i < $len; $i++ ) {
			$crc ^= ord( $data[ $i ] ) << 8;
			for ( $b = 0; $b < 8; $b++ ) {
				$crc = ( $crc & 0x8000 ) ? ( ( $crc << 1 ) ^ 0x1021 ) & 0xFFFF : ( $crc << 1 ) & 0xFFFF;
			}
		}
		return $crc;
	}

	/**
	 * The primary that owns a slot, from a CLUSTER SLOTS reply.
	 *
	 * @param mixed  $reply     CLUSTER SLOTS reply.
	 * @param int    $slot      Slot to find.
	 * @param string $seed_host Host the reply came from; an empty address in the reply means that host.
	 * @return array{host:string,port:int}|null
	 */
	public static function slot_owner( $reply, int $slot, string $seed_host ): ?array {
		if ( ! is_array( $reply ) ) {
			return null;
		}
		foreach ( $reply as $range ) {
			if ( ! is_array( $range ) || count( $range ) < 3 || ! is_array( $range[2] ) || count( $range[2] ) < 2 ) {
				continue;
			}
			if ( $slot < (int) $range[0] || $slot > (int) $range[1] ) {
				continue;
			}
			$host = is_string( $range[2][0] ) ? $range[2][0] : '';
			$port = (int) $range[2][1];
			if ( '' === $host || '?' === $host ) {
				$host = $seed_host;
			}
			return $port > 0 ? array(
				'host' => $host,
				'port' => $port,
			) : null;
		}
		return null;
	}

	/**
	 * The replicas of the primary that owns $slot, from a CLUSTER SLOTS
	 * reply: every node after the first in the slot's range.
	 *
	 * @param mixed  $reply     Reply.
	 * @param int    $slot      Hash slot.
	 * @param string $seed_host Host to use when a node names none.
	 * @return array<int,array{host:string,port:int}>
	 */
	public static function slot_replicas( $reply, int $slot, string $seed_host ): array {
		$out = array();
		if ( ! is_array( $reply ) ) {
			return $out;
		}
		foreach ( $reply as $range ) {
			if ( ! is_array( $range ) || count( $range ) < 3 || $slot < (int) $range[0] || $slot > (int) $range[1] ) {
				continue;
			}
			foreach ( array_slice( $range, 3 ) as $node ) {
				if ( ! is_array( $node ) || count( $node ) < 2 || (int) $node[1] <= 0 ) {
					continue;
				}
				$host  = is_string( $node[0] ) && '' !== $node[0] && '?' !== $node[0] ? $node[0] : $seed_host;
				$out[] = array(
					'host' => $host,
					'port' => (int) $node[1],
				);
			}
			break;
		}
		return array_slice( $out, 0, self::MAX_SERVERS );
	}

	/**
	 * The replicas a sentinel lists for a service that are up and in step
	 * with the primary, from a SENTINEL replicas reply: one flat list of
	 * names and values per replica.
	 *
	 * @param mixed $reply Reply.
	 * @return array<int,array{host:string,port:int}>
	 */
	public static function sentinel_replicas( $reply ): array {
		$out = array();
		if ( ! is_array( $reply ) ) {
			return $out;
		}
		foreach ( $reply as $flat ) {
			if ( ! is_array( $flat ) ) {
				continue;
			}
			$row  = array();
			$flat = array_values( $flat );
			for ( $i = 0; $i + 1 < count( $flat ); $i += 2 ) {
				if ( is_scalar( $flat[ $i ] ) && is_scalar( $flat[ $i + 1 ] ) ) {
					$row[ (string) $flat[ $i ] ] = (string) $flat[ $i + 1 ];
				}
			}
			$flags = ',' . ( $row['flags'] ?? '' ) . ',';
			if ( '' === ( $row['ip'] ?? '' ) || (int) ( $row['port'] ?? 0 ) <= 0
				|| false !== strpos( $flags, ',s_down,' ) || false !== strpos( $flags, ',o_down,' ) || false !== strpos( $flags, ',disconnected,' )
				|| ( isset( $row['master-link-status'] ) && 'ok' !== $row['master-link-status'] ) ) {
				continue;
			}
			$out[] = array(
				'host' => $row['ip'],
				'port' => (int) $row['port'],
			);
		}
		return array_slice( $out, 0, self::MAX_SERVERS );
	}

	/**
	 * The primary a sentinel reports for a service, from a
	 * SENTINEL get-master-addr-by-name reply.
	 *
	 * @param mixed $reply Reply: array( host, port ), or nil for an unknown service.
	 * @return array{host:string,port:int}|null
	 */
	public static function sentinel_reply( $reply ): ?array {
		if ( ! is_array( $reply ) || count( $reply ) < 2 || ! is_scalar( $reply[0] ) ) {
			return null;
		}
		$host = (string) $reply[0];
		$port = (int) $reply[1];
		return ( '' !== $host && $port > 0 ) ? array(
			'host' => $host,
			'port' => $port,
		) : null;
	}

	/**
	 * A reply or error that means the cached primary is no longer the one to
	 * use: a cluster moved the slot or is failing over, or a server that was
	 * the primary is now a replica.
	 */
	public static function is_topology_error( string $message ): bool {
		return 1 === preg_match( '/\A-?(MOVED|ASK|CLUSTERDOWN|TRYAGAIN|READONLY|MASTERDOWN)\b/i', ltrim( $message ) );
	}

	// --- Object Cache Pro's WP_REDIS_CONFIG ------------------------------------

	/**
	 * xSpeed settings for the cluster, sentinel, replication and TLS parts of
	 * an Object Cache Pro WP_REDIS_CONFIG array.
	 *
	 * The switch from that plugin can carry these across now that the drop-in
	 * runs them. Its tuning keys (cluster_failover, replication_strategy and
	 * so on) have no Free setting and are listed as `ignored`.
	 *
	 * @param array $config WP_REDIS_CONFIG.
	 * @return array{settings:array<string,mixed>,ignored:string[]}
	 */
	public static function from_ocp_config( array $config ): array {
		$out      = array();
		$node_tls = false;
		if ( ! empty( $config['cluster'] ) && ( is_array( $config['cluster'] ) || is_string( $config['cluster'] ) ) ) {
			$out['redis_topology'] = 'cluster';
			$out['redis_servers']  = self::read_servers( '', $config['cluster'] );
		} elseif ( ! empty( $config['sentinels'] ) && is_array( $config['sentinels'] ) ) {
			$out['redis_topology']         = 'sentinel';
			$out['redis_servers']          = self::read_servers( '', $config['sentinels'] );
			$out['redis_sentinel_service'] = isset( $config['service'] ) && is_string( $config['service'] ) ? $config['service'] : 'mymaster';
		} elseif ( ! empty( $config['servers'] ) && is_array( $config['servers'] ) ) {
			$nodes = self::parse_servers( $config['servers'], 6379 );
			if ( ! empty( $nodes ) ) {
				$split                 = self::split_replication( $nodes, $nodes[0] );
				$out['redis_topology'] = 'replication';
				$out['redis_host']     = $split['primary']['host'];
				$out['redis_port']     = $split['primary']['port'];
				$lines                 = array();
				foreach ( $split['replicas'] as $node ) {
					$lines[] = $node['host'] . ':' . $node['port'];
				}
				// The fields keep bare host:port, so the scheme has to be
				// read here: tls:// and rediss:// URLs lost their encryption.
				foreach ( $nodes as $node ) {
					$node_tls = $node_tls || $node['tls'];
				}
				$out['redis_servers'] = implode( "\n", $lines );
			}
		}

		$tls = $node_tls || ( isset( $config['scheme'] ) && is_string( $config['scheme'] ) && self::is_tls( $config['scheme'], '' ) )
			|| ( isset( $config['host'] ) && is_string( $config['host'] ) && self::is_tls( '', $config['host'] ) );
		foreach ( self::parse_servers( isset( $out['redis_servers'] ) ? $out['redis_servers'] : '', 6379 ) as $node ) {
			$tls = $tls || $node['tls'];
		}
		if ( $tls ) {
			$out['redis_scheme'] = 'tls';
		}
		if ( isset( $config['tls_options'] ) && is_array( $config['tls_options'] ) ) {
			$opts = $config['tls_options'];
			if ( array_key_exists( 'verify_peer', $opts ) ) {
				$out['redis_tls_verify'] = (bool) $opts['verify_peer'];
			}
			foreach ( array( 'cafile' => 'redis_tls_ca', 'local_cert' => 'redis_tls_cert', 'local_pk' => 'redis_tls_key' ) as $part => $field ) {
				if ( isset( $opts[ $part ] ) && is_string( $opts[ $part ] ) ) {
					$out[ $field ] = $opts[ $part ];
				}
			}
		}
		if ( isset( $config['client'] ) && is_string( $config['client'] ) ) {
			$client = self::read_client( '', $config['client'] );
			if ( 'auto' !== $client ) {
				$out['redis_client'] = $client;
			}
		}

		$ignored = array();
		foreach ( array( 'cluster_failover', 'replication_strategy', 'shared', 'relay', 'strict', 'retries', 'backoff' ) as $key ) {
			if ( array_key_exists( $key, $config ) ) {
				$ignored[] = $key;
			}
		}
		return array(
			'settings' => $out,
			'ignored'  => $ignored,
		);
	}
}
