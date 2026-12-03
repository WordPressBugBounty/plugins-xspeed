<?php
/**
 * The list of extension files the object cache drop-in loads (#980).
 *
 * The drop-in runs before any plugin, so an add-on that wants to change how
 * it reads, stores or encodes values cannot use hooks. It asks through the
 * `xspeed_object_cache_extensions` filter instead, and this class writes the
 * answer to xspeed-object-cache-extensions.php beside the drop-in. The
 * drop-in loads only the files listed there, and only from inside a plugin's
 * folder. An entry may carry an end time, after which the drop-in skips it
 * without waiting for a sync. docs/adr/0003-object-cache-extension-seam.md
 * explains the design.
 *
 * @package XSpeed
 */

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Object_Cache_Extensions {

	/** File beside the drop-in. The drop-in has the same name in xspeed_oc_extension_list(). */
	public const FILE = 'xspeed-object-cache-extensions.php';

	/** Option holding the list last written. */
	public const OPTION = 'xspeed_oc_extensions';

	/** Option holding the end times last written, Unix seconds keyed by file. */
	public const EXPIRES_OPTION = 'xspeed_oc_extension_expires';

	/** Cron event that syncs once the earliest end time has passed. */
	public const EXPIRY_HOOK = 'xspeed_oc_extension_expiry';

	/** Option the drop-in writes when an extension did not load. */
	public const FAILURE_OPTION = 'xspeed_oc_extension_failure';

	/** Filter an add-on uses to ask for its file. */
	public const FILTER = 'xspeed_object_cache_extensions';

	/** Most files the drop-in loads; it skips the rest. */
	public const MAX = 8;

	/** Absolute path of the list file. */
	public static function path(): string {
		return WP_CONTENT_DIR . '/' . self::FILE;
	}

	/**
	 * The files add-ons ask for, as paths relative to the plugins folder.
	 * An entry that is not a .php file inside a plugin's folder, or not on
	 * disk, is left out, and so is one whose end time has passed or cannot
	 * be read.
	 *
	 * @param string     $leaving Plugin being deactivated (its basename), whose
	 *                            files are left out although its filter still runs.
	 * @param array|null $expires Set to the end time of each returned file
	 *                            that has one, Unix seconds keyed by file.
	 * @return string[]
	 */
	public static function wanted( string $leaving = '', ?array &$expires = null ): array {
		$expires = array();
		/**
		 * Extension files the object cache drop-in should load.
		 *
		 * @param array $files Each an absolute path or a path relative to
		 *                     WP_PLUGIN_DIR, or array( 'file' => path,
		 *                     'expires' => Unix seconds ) for a file the
		 *                     drop-in stops loading at that time.
		 */
		$asked = apply_filters( 'xspeed_object_cache_extensions', array() );
		if ( empty( $asked ) || ! is_array( $asked ) ) {
			return array();
		}
		$plugins = rtrim( wp_normalize_path( WP_PLUGIN_DIR ), '/' ) . '/';
		$skip    = false !== strpos( $leaving, '/' ) ? strstr( $leaving, '/', true ) : '';
		$now     = time();
		$out     = array();
		foreach ( $asked as $file ) {
			$end = null;
			if ( is_array( $file ) ) {
				if ( array_key_exists( 'expires', $file ) && null !== $file['expires'] ) {
					$end = self::end_time( $file['expires'] );
					// A time that cannot be read, or one already past, fails closed.
					if ( null === $end || $end <= $now ) {
						continue;
					}
				}
				$file = $file['file'] ?? null;
			}
			if ( ! is_string( $file ) || '' === $file ) {
				continue;
			}
			$file = wp_normalize_path( $file );
			if ( 0 === strpos( $file, $plugins ) ) {
				$file = substr( $file, strlen( $plugins ) );
			}
			if ( ! self::is_valid_entry( $file ) ) {
				continue;
			}
			if ( '' !== $skip && strstr( $file, '/', true ) === $skip ) {
				continue;
			}
			if ( ! is_file( $plugins . $file ) ) {
				continue;
			}
			// Asked for twice: the later end wins, and no end beats any end.
			if ( array_key_exists( $file, $out ) ) {
				$end = null === $end || null === $out[ $file ] ? null : max( $end, $out[ $file ] );
			}
			$out[ $file ] = $end;
		}
		$files = array_keys( $out );
		sort( $files );
		$files = array_slice( $files, 0, self::MAX );
		foreach ( $files as $file ) {
			if ( null !== $out[ $file ] ) {
				$expires[ $file ] = $out[ $file ];
			}
		}
		ksort( $expires );
		return $files;
	}

	/** A positive whole number of Unix seconds, or null. */
	private static function end_time( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}
		if ( is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]{0,18}\z/', $value ) ) {
			return (int) $value;
		}
		return null;
	}

	/**
	 * The same shape rule the drop-in applies: a .php file one folder or
	 * more inside the plugins folder, with no `.` or `..` part.
	 */
	public static function is_valid_entry( string $file ): bool {
		return '' !== $file
			&& false === strpos( $file, "\0" )
			&& false === strpos( $file, '\\' )
			&& 1 === preg_match( '#\A[^/]+/.+\.php\z#', $file )
			&& 0 === preg_match( '#(?:\A|/)\.\.?(?:/|\z)#', $file );
	}

	/** @return string[] The list last written. */
	public static function written(): array {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
	}

	/** @return array<string,int> The end times last written, keyed by file. */
	public static function written_expires(): array {
		$map = get_option( self::EXPIRES_OPTION, array() );
		if ( ! is_array( $map ) ) {
			return array();
		}
		$out = array();
		foreach ( $map as $file => $end ) {
			if ( is_string( $file ) && is_int( $end ) && $end > 0 ) {
				$out[ $file ] = $end;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Write the list when it changed, or remove the file when nothing asks.
	 *
	 * A new list means a different codec or key store reads what is cached,
	 * so the generation moves afterwards: values written for the old list
	 * are not read by the new one. Requests still running the old list may
	 * write a few values into the new generation; a wrapped value with no
	 * codec reads as a miss (and the next add() replaces it), and a key
	 * store treats a key of another type as a miss, so those are rebuilt
	 * rather than misread.
	 *
	 * @param string $leaving Plugin being deactivated, see wanted().
	 * @return bool False when the file could not be written or removed.
	 */
	public static function sync( string $leaving = '' ): bool {
		// One list file serves the whole network, so only the main site's
		// plugins and licence decide it. A logged-out request to a subsite
		// without the add-on's licence emptied it and turned the add-on off
		// for every site (R9).
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'is_main_site' ) && ! is_main_site() ) {
			return true;
		}
		$want = self::wanted( $leaving, $want_ends );
		$path = self::path();
		if ( empty( $want ) && ! file_exists( $path ) ) {
			// The usual case, on every admin page: no file read and no option
			// read, so a site with no extension pays nothing for this check.
			return true;
		}
		if ( ! Object_Cache::is_our_dropin_present() ) {
			$want      = array();
			$want_ends = array();
		}
		$have      = self::written();
		$have_ends = self::written_expires();
		if ( $want === $have && $want_ends === $have_ends && ( empty( $want ) ? ! file_exists( $path ) : file_exists( $path ) ) ) {
			self::schedule_expiry( $want_ends, false );
			return true;
		}
		$ok = empty( $want ) ? self::delete() : self::write( $want, $want_ends );
		if ( ! $ok ) {
			return false;
		}
		update_option( self::OPTION, $want, false );
		if ( empty( $want_ends ) ) {
			delete_option( self::EXPIRES_OPTION );
		} else {
			update_option( self::EXPIRES_OPTION, $want_ends, false );
		}
		self::schedule_expiry( $want_ends, true );
		// What the drop-in loads now: an entry past its end time has been
		// skipped since then. Bringing it back (a licence renewed before
		// any sync dropped it) is a change of set like any other.
		$now  = time();
		$live = array_values(
			array_filter(
				$have,
				static function ( $file ) use ( $have_ends, $now ) {
					return ! isset( $have_ends[ $file ] ) || $have_ends[ $file ] > $now;
				}
			)
		);
		if ( $want !== $have ) {
			delete_option( self::FAILURE_OPTION );
		}
		if ( $want !== $have || $want !== $live ) {
			if ( Object_Cache::is_our_dropin_present() && ! Object_Cache::advance_generation() ) {
				// Redis is not reachable now: the queued bumps retry from cron
				// and admin pages.
				Object_Cache::schedule_generation_drain();
			}
		}
		return true;
	}

	/**
	 * Keep one cron event at the earliest end time, so the list loses an
	 * entry soon after the drop-in starts skipping it.
	 *
	 * @param array<string,int> $ends  End times, keyed by file.
	 * @param bool              $reset The list was rewritten: drop the old event first.
	 */
	public static function schedule_expiry( array $ends, bool $reset ): void {
		if ( $reset ) {
			wp_clear_scheduled_hook( self::EXPIRY_HOOK );
		}
		if ( empty( $ends ) || wp_next_scheduled( self::EXPIRY_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( (int) min( $ends ), self::EXPIRY_HOOK );
	}

	/**
	 * What status shows: the list as written, each end time, and the last
	 * file that did not load, from any request.
	 *
	 * @return array{files:string[],expires:array<string,int>,last_failure:array{file:string,state:string,reason:string,at:int}|null}
	 */
	public static function status(): array {
		$failure = get_option( self::FAILURE_OPTION );
		return array(
			'files'        => self::written(),
			'expires'      => self::written_expires(),
			'last_failure' => is_array( $failure ) && isset( $failure['file'], $failure['state'], $failure['reason'] )
				? array(
					'file'   => (string) $failure['file'],
					'state'  => (string) $failure['state'],
					'reason' => (string) $failure['reason'],
					'at'     => (int) ( $failure['at'] ?? 0 ),
				)
				: null,
		);
	}

	/** Remove the file and the record of it. */
	public static function remove(): bool {
		$ok = self::delete();
		if ( $ok ) {
			delete_option( self::OPTION );
			delete_option( self::EXPIRES_OPTION );
			delete_option( self::FAILURE_OPTION );
			wp_clear_scheduled_hook( self::EXPIRY_HOOK );
		}
		return $ok;
	}

	/**
	 * The list file's contents.
	 *
	 * @param string[]          $files Checked entries.
	 * @param array<string,int> $ends  End times, keyed by file.
	 */
	private static function body( array $files, array $ends ): string {
		$data = array( 'files' => array_values( $files ) );
		if ( ! empty( $ends ) ) {
			$data['expires'] = $ends;
		}
		return "<?php\n"
			. "/**\n"
			. " * Object cache extension files, relative to the plugins folder.\n"
			. " * Written by xSpeed from the xspeed_object_cache_extensions filter and\n"
			. " * read by object-cache.php before WordPress loads. Rewritten on sync.\n"
			. " */\n"
			. "defined( 'ABSPATH' ) || exit;\n\n"
			. 'return ' . var_export( $data, true ) . ";\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes a PHP array literal, not debug output.
	}

	/**
	 * @param string[]          $files Checked entries.
	 * @param array<string,int> $ends  End times, keyed by file.
	 */
	private static function write( array $files, array $ends = array() ): bool {
		$fs = Object_Cache::filesystem();
		if ( ! $fs ) {
			return false;
		}
		$body = self::body( $files, $ends );

		// The drop-in includes this file before WordPress loads, so a reader
		// must never see half of it: write beside it and rename into place.
		$path = self::path();
		$tmp  = $path . '.' . wp_generate_password( 8, false ) . '.tmp';
		if ( ! $fs->put_contents( $tmp, $body, FS_CHMOD_FILE ) ) {
			return false;
		}
		if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- WP_Filesystem has no atomic move; failure is reported.
			$fs->delete( $tmp );
			return false;
		}
		Object_Cache::invalidate_compiled( $path );
		return true;
	}

	private static function delete(): bool {
		$path = self::path();
		if ( ! file_exists( $path ) ) {
			return true;
		}
		wp_delete_file( $path );
		Object_Cache::invalidate_compiled( $path );
		return ! file_exists( $path );
	}
}
