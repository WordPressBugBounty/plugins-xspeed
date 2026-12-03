<?php
/**
 * XSpeed_Memcached_Client — a minimal, dependency-free Memcached client.
 *
 * Speaks the Memcached text protocol directly over a TCP socket, so xSpeed's
 * object cache can use Memcached WITHOUT the PHP `memcached`/`memcache`
 * extension and WITHOUT bundling a library. Implements exactly the commands the
 * object cache needs:
 *
 *   set, get, delete, incr, decr, flush_all, version (ping)
 *
 * Counterpart to Redis_Client. Like it, this is intentionally minimal — one
 * method per command — and never throws past connect(); failures return false
 * so the object cache degrades gracefully instead of fataling the site.
 *
 * Protocol: https://github.com/memcached/memcached/blob/master/doc/protocol.txt
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

class Memcached_Client {

	/** @var resource|null */
	private $sock = null;

	/** @var string */
	private $host;

	/** @var int */
	private $port;

	/** @var float */
	private $timeout;

	/**
	 * The server's reply to the last add(): NOT_STORED when the key exists,
	 * SERVER_ERROR when the value was refused, such as one over the item size
	 * limit. Empty when the command could not be sent.
	 *
	 * @var string
	 */
	public $last_reply = '';

	public function __construct( string $host = '127.0.0.1', int $port = 11211, float $timeout = 1.0 ) {
		$this->host    = $host;
		$this->port    = $port;
		$this->timeout = $timeout > 0 ? $timeout : 1.0;
	}

	public function connect(): bool {
		$errno  = 0;
		$errstr = '';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- A raw stream socket is the only way to speak the Memcached protocol; WP_Filesystem cannot open TCP sockets. Errors are captured via $errno/$errstr and surfaced as a boolean.
		$sock = @stream_socket_client(
			"tcp://{$this->host}:{$this->port}",
			$errno,
			$errstr,
			$this->timeout,
			STREAM_CLIENT_CONNECT
		);
		if ( ! $sock ) {
			// See class-redis-client.php: the `@`-suppressed warning still
			// lingers in error_get_last(), which WP reads to tag the admin
			// page `php-error` (empty banner above the menu). We handle the
			// failure gracefully, so clear it.
			if ( function_exists( 'error_clear_last' ) ) {
				error_clear_last();
			}
			return false;
		}
		stream_set_timeout( $sock, (int) $this->timeout, (int) ( ( $this->timeout - (int) $this->timeout ) * 1000000 ) );
		$this->sock = $sock;
		return true;
	}

	public function is_connected(): bool {
		return is_resource( $this->sock );
	}

	/** A liveness probe — returns the server version string, or false. */
	public function version() {
		if ( ! $this->write( "version\r\n" ) ) {
			return false;
		}
		$line = $this->read_line();
		// Reply: "VERSION 1.6.21".
		if ( is_string( $line ) && 0 === strpos( $line, 'VERSION' ) ) {
			return trim( substr( $line, 8 ) );
		}
		return false;
	}

	/**
	 * Store a value. $exptime is seconds (0 = never expire). Memcached reads
	 * a number over 30 days as a unix timestamp, so the object cache turns a
	 * longer lifetime into one before it gets here.
	 */
	public function set( string $key, string $value, int $exptime = 0 ): bool {
		$key   = $this->sanitize_key( $key );
		$bytes = strlen( $value );
		$cmd   = "set {$key} 0 {$exptime} {$bytes}\r\n{$value}\r\n";
		if ( ! $this->write( $cmd ) ) {
			return false;
		}
		return 'STORED' === $this->read_line();
	}

	/**
	 * Atomic add — stores only if the key does NOT already exist (the native
	 * memcached `add` storage command). Returns true on STORED, false on
	 * NOT_STORED (key present) or error. Used by the drop-in's wp_cache_add
	 * so it honours add semantics across requests, not just the runtime
	 * cache. (FBS-82111 Bug 2)
	 */
	public function add( string $key, string $value, int $exptime = 0 ): bool {
		$key   = $this->sanitize_key( $key );
		$bytes = strlen( $value );
		$cmd   = "add {$key} 0 {$exptime} {$bytes}\r\n{$value}\r\n";
		$this->last_reply = '';
		if ( ! $this->write( $cmd ) ) {
			return false;
		}
		$this->last_reply = (string) $this->read_line();
		return 'STORED' === $this->last_reply;
	}

	/**
	 * Whether a VALUE line's flags say the bytes are text this client can
	 * hand back. This client writes flags 0. The PHP memcached extension
	 * marks a value it compressed (16 and up) or serialized in its own
	 * format (types 4 and up); those bytes mean nothing here. After a site
	 * moved to a PHP without the extension, a compressed alloptions came
	 * back as a string and every request died. Its string, number and
	 * boolean types (0 to 3) are plain text and stay readable.
	 *
	 * @param string[] $parts The VALUE line split on spaces.
	 */
	private static function readable( array $parts ): bool {
		$flags = isset( $parts[2] ) ? (int) $parts[2] : 0;
		return $flags >= 0 && $flags <= 3;
	}

	/**
	 * Delete keys holding values this client cannot read. Each read of one
	 * is a miss, and WordPress stores its rebuilt value with add(), which
	 * the old value would refuse for as long as it lives: alloptions, which
	 * never expires, would be read from the database on every request.
	 *
	 * @param string[] $keys Sanitized keys.
	 */
	private function drop_unreadable( array $keys ): void {
		foreach ( $keys as $key ) {
			if ( $this->write( "delete {$key}\r\n" ) ) {
				$this->read_line();
			}
		}
	}

	/** @return string|false The value, or false when the key is missing. */
	public function get( string $key ) {
		$key = $this->sanitize_key( $key );
		if ( ! $this->write( "get {$key}\r\n" ) ) {
			return false;
		}
		$line = $this->read_line();
		if ( ! is_string( $line ) || 0 !== strpos( $line, 'VALUE' ) ) {
			if ( is_string( $line ) && 'END' !== $line && ! preg_match( '/^(?:CLIENT_|SERVER_)?ERROR/', $line ) ) {
				// A reply to some earlier command: out of step. An error
				// reply is this command's own answer.
				$this->drop();
			}
			return false; // END = miss.
		}
		// "VALUE <key> <flags> <bytes>".
		$parts = explode( ' ', $line );
		if ( ( $parts[1] ?? '' ) !== $key ) {
			// Another command's late reply: the socket is out of step.
			$this->drop();
			return false;
		}
		$bytes = isset( $parts[3] ) ? (int) $parts[3] : 0;
		$data  = $this->read_bytes( $bytes + 2 ); // +2 for trailing CRLF.
		// Consume the trailing "END".
		if ( false !== $data && 'END' !== $this->read_line() ) {
			$this->drop();
			return false;
		}
		if ( false !== $data && ! self::readable( $parts ) ) {
			$this->drop_unreadable( array( $key ) );
			return false;
		}
		return false === $data ? false : substr( $data, 0, $bytes );
	}

	/**
	 * Read several keys in one round trip (`get k1 k2 ...`).
	 *
	 * @param string[] $keys Keys to read.
	 * @return array<string,string>|false Found values keyed by the caller's
	 *                                    key; missing keys are left out.
	 *                                    False on a socket error.
	 */
	public function get_multi( array $keys ) {
		$out     = array();
		$foreign = array();
		foreach ( array_chunk( array_values( $keys ), 100 ) as $chunk ) {
			$map = array();
			foreach ( $chunk as $key ) {
				$map[ $this->sanitize_key( (string) $key ) ] = (string) $key;
			}
			if ( ! $this->write( 'get ' . implode( ' ', array_keys( $map ) ) . "\r\n" ) ) {
				return false;
			}
			while ( true ) {
				$line = $this->read_line();
				if ( 'END' === $line ) {
					break;
				}
				if ( ! is_string( $line ) || 0 !== strpos( $line, 'VALUE' ) ) {
					return false;
				}
				// "VALUE <key> <flags> <bytes>".
				$parts = explode( ' ', $line );
				$bytes = isset( $parts[3] ) ? (int) $parts[3] : 0;
				$data  = $this->read_bytes( $bytes + 2 );
				if ( false === $data ) {
					return false;
				}
				if ( ! isset( $parts[1], $map[ $parts[1] ] ) ) {
					// Not a key this command asked for: a late reply.
					$this->drop();
					return false;
				}
				if ( ! self::readable( $parts ) ) {
					$foreign[] = (string) ( $parts[1] ?? '' );
					continue;
				}
				if ( isset( $parts[1], $map[ $parts[1] ] ) ) {
					$out[ $map[ $parts[1] ] ] = substr( $data, 0, $bytes );
				}
			}
		}
		// After the replies, so the deletes do not interleave with them.
		$this->drop_unreadable( array_filter( $foreign ) );
		return $out;
	}

	public function delete( string $key ): bool {
		$key = $this->sanitize_key( $key );
		if ( ! $this->write( "delete {$key}\r\n" ) ) {
			return false;
		}
		$r = $this->read_line();
		return 'DELETED' === $r || 'NOT_FOUND' === $r;
	}

	/** @return int|false New value, or false on error / missing key. */
	public function incr( string $key, int $offset ) {
		$key = $this->sanitize_key( $key );
		if ( ! $this->write( "incr {$key} {$offset}\r\n" ) ) {
			return false;
		}
		$r = $this->read_line();
		return is_numeric( $r ) ? (int) $r : false;
	}

	/** @return int|false New value, or false on error / missing key. */
	public function decr( string $key, int $offset ) {
		$key = $this->sanitize_key( $key );
		if ( ! $this->write( "decr {$key} {$offset}\r\n" ) ) {
			return false;
		}
		$r = $this->read_line();
		return is_numeric( $r ) ? (int) $r : false;
	}

	public function flush_all(): bool {
		if ( ! $this->write( "flush_all\r\n" ) ) {
			return false;
		}
		return 'OK' === $this->read_line();
	}

	public function close(): void {
		if ( is_resource( $this->sock ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing a raw TCP socket opened with stream_socket_client.
			@fclose( $this->sock ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort close on shutdown.
		}
		$this->sock = null;
	}

	// --- Protocol primitives ------------------------------------------------

	/**
	 * Memcached keys must be <=250 bytes and contain no control chars or
	 * spaces. The object cache's keys can contain colons/spaces via the salt,
	 * so hash anything risky to a safe fixed-length token.
	 */
	private function sanitize_key( string $key ): string {
		if ( strlen( $key ) > 250 || preg_match( '/[\x00-\x20\x7f]/', $key ) ) {
			return 'xs_' . md5( $key );
		}
		return $key;
	}

	private function write( string $payload ): bool {
		if ( ! is_resource( $this->sock ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.NoSilencedErrors.Discouraged -- Writing to the Memcached TCP socket; WP_Filesystem has no socket transport. Failure returns false and the cache degrades.
		$ok = @fwrite( $this->sock, $payload );
		if ( false === $ok ) {
			$this->sock = null;
			return false;
		}
		return true;
	}

	private function read_line() {
		if ( ! is_resource( $this->sock ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets, WordPress.PHP.NoSilencedErrors.Discouraged -- Reading a line from the Memcached TCP socket.
		$line = @fgets( $this->sock );
		if ( false === $line ) {
			$this->drop();
			return false;
		}
		return rtrim( $line, "\r\n" );
	}

	private function read_bytes( int $n ) {
		if ( ! is_resource( $this->sock ) ) {
			return false;
		}
		$buf = '';
		while ( strlen( $buf ) < $n ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.PHP.NoSilencedErrors.Discouraged -- Reading the value body from the Memcached TCP socket.
			$chunk = @fread( $this->sock, $n - strlen( $buf ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$buf .= $chunk;
		}
		if ( strlen( $buf ) < $n ) {
			// A timeout or a closed connection mid-value. Whatever the server
			// still sends belongs to this command, so the next one on this
			// socket would read it as its own reply: the next key got this
			// key's value.
			$this->drop();
			return false;
		}
		return $buf;
	}

	/**
	 * Whether the socket is open. False after a timeout or a short read,
	 * which closed it: the caller stops using this server for the request.
	 */
	public function connected(): bool {
		return is_resource( $this->sock );
	}

	/** Close the socket; every later command fails at once instead of waiting. */
	private function drop(): void {
		if ( is_resource( $this->sock ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the Memcached TCP socket.
			fclose( $this->sock );
		}
		$this->sock = null;
	}
}
