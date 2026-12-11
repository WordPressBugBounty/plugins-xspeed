<?php
/**
 * Cache garbage collection.
 *
 * Invalidation everywhere else in the plugin is event-driven: a post save, a
 * settings change, a theme switch, an explicit purge. A site that fires none
 * of those — a brochure site, a docs portal, a finished catalog — never
 * deletes anything. The PHP serve path age-checks a file before using it, but
 * the nginx and Apache static rewrites only test that the file exists: a web
 * server cannot compare a file's age with a deadline. On those servers this
 * collector IS the expiry, which is why the static tree also gets an hourly
 * sweep of its own (#645). Without it a page outlived Cache expiry, and a
 * nonce-bearing page its 12-hour cap, by up to a day.
 *
 * Minified assets are worse: they are named by content (Minifier::
 * rewrite_asset), so every plugin or theme update mints a new min/ file and
 * orphans the old one permanently. The per-source manifests that map a
 * source to its current name (min/manifests/<blog>/*.json) orphan the same
 * way when a source goes away or its output is collected.
 *
 * This adds the missing time-driven collector — a daily `xspeed_gc` cron that
 * sweeps in three phases:
 *
 *   flat    wp-content/cache/xspeed/<md5>.html         per-entry TTL
 *   static  wp-content/cache/xspeed-static/**\/index.html   global TTL
 *   min     wp-content/cache/xspeed/min/**\/*.css|js   long max-age
 *           plus min/manifests/**\/*.json               long max-age, orphans only
 *
 * The page phases also drop a fresh page that links a page builder's file
 * that is gone (Divi's et-cache/, #764). That needs the page read, which is
 * why it happens here and not while a page is served.
 *
 * Deliberately NOT swept: `rest/*.json`. A REST entry's TTL is resolved per
 * request through the `xspeed_rest_cache_ttl` filter and is never written to
 * disk (Rest_Cache::ttl_for), so nothing on disk tells GC when one expired.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Cache_GC {

	/** Daily cron hook. */
	public const CRON_HOOK = 'xspeed_gc';

	/** Hourly cron hook that sweeps only the static tree. */
	public const STATIC_CRON_HOOK = 'xspeed_gc_static';

	/** Where the static sweep's resume point is stored. */
	public const STATIC_CURSOR_OPTION = 'xspeed_gc_static_cursor';

	/** Where the resume point between capped runs is stored. */
	public const CURSOR_OPTION = 'xspeed_gc_cursor';

	/** Candidate files examined per run before the sweep pauses. */
	public const DEFAULT_BUDGET = 5000;

	/** Sweep order. A run walks these in sequence until the budget is spent. */
	private const PHASES = array( 'flat', 'static', 'min' );

	/**
	 * Folders under wp-content where a page builder writes CSS and JS it
	 * deletes and renames on its own schedule.
	 *
	 * Divi's Static CSS File Generation writes to et-cache/ and deletes from
	 * places that fire no hook xSpeed can hear, such as the Builder's
	 * "Clear" button. A new file carries a new timestamp in its name, so a
	 * cached page keeps linking a file that will never exist again and loads
	 * without its layout. (#764)
	 */
	private const BUILDER_ASSET_DIRS = array( 'et-cache' );

	/**
	 * Register the daily event if it isn't already scheduled.
	 *
	 * Called from both CacheModule::activate() (fresh installs) and
	 * CacheModule::boot() (sites that upgraded into this version and will
	 * never run the activation hook again).
	 */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			// An hour out rather than immediately: activation already does
			// enough filesystem work, and nothing here is urgent.
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
		if ( ! wp_next_scheduled( self::STATIC_CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::STATIC_CRON_HOOK );
		}
	}

	/** Drop the events. Called from CacheModule::deactivate(). */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::STATIC_CRON_HOOK );
	}

	/**
	 * Hourly: delete static pages past their expiry or nonce deadline.
	 *
	 * The web server serves this tree without asking PHP, so a file only
	 * stops being served when it is deleted. Same budget and resume point
	 * as run(), kept in its own option so the two sweeps never move each
	 * other's place. (#645)
	 *
	 * @param string $cause Who asked, for the activity log.
	 * @return int Files removed.
	 */
	public static function run_static( string $cause = 'hourly static sweep' ): int {
		// This site's pages only. On a network every site books its own
		// sweep, and walking the shared tree applied the shortest expiry on
		// the network to every site's pages.
		$root = self::static_dir_for_url( home_url( '/' ) );
		if ( null === $root ) {
			return 0;
		}
		self::reset_reference_index();
		$budget      = self::budget();
		$after       = (string) get_option( self::STATIC_CURSOR_OPTION, '' );
		$default_ttl = self::default_ttl();

		list( $removed, $stopped_at ) = self::sweep_phase( 'static', $after, $budget, time(), $default_ttl, 0, $root );

		if ( '' !== $stopped_at ) {
			update_option( self::STATIC_CURSOR_OPTION, $stopped_at, false );
		} else {
			delete_option( self::STATIC_CURSOR_OPTION );
		}
		// Its own stats, and no activity line: an hourly sweep would push real
		// purges out of the log and overwrite the daily run's figures.
		$stats = Cache::get_stats_option();
		Cache::update_stats(
			array(
				'last_static_gc'       => time(),
				'static_gc_removed'    => $removed,
				'static_gc_removed_total' => (int) ( $stats['static_gc_removed_total'] ?? 0 ) + $removed,
			)
		);
		if ( $removed > 0 ) {
			Cache_Inventory::invalidate();
		}
		unset( $cause );
		return $removed;
	}

	/**
	 * Delete one URL's static page when it is past its deadline.
	 *
	 * The preloader calls this before it requests a URL. Otherwise the web
	 * server answered the crawl with the expired file as a HIT, nothing was
	 * rebuilt, and the collector deleted the page half an hour later, so
	 * it stayed uncached until a visitor came. (#645)
	 *
	 * @param string $url Absolute URL about to be warmed.
	 * @return bool True when an expired page was deleted.
	 */
	public static function expire_static_url( string $url ): bool {
		if ( ! defined( 'XSPEED_CACHE_STATIC_DIR' ) ) {
			return false;
		}
		$dir = self::static_dir_for_url( $url );
		if ( null === $dir ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		$rel   = Cache::static_path( '/' . ltrim( (string) ( $parts['path'] ?? '/' ), '/' ) );
		if ( null === $rel || '' !== (string) ( $parts['query'] ?? '' ) ) {
			return false;
		}
		$file  = $dir . $rel . '/index.html';
		$mtime = is_file( $file ) ? @filemtime( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false is handled.
		if ( false === $mtime ) {
			return false;
		}
		if ( time() - $mtime < self::page_max_age( 'static', $file, self::default_ttl() ) ) {
			return false;
		}
		// The same delete the sweep does: index.html, its compressed copies
		// and the deadline marker.
		return self::delete_entry( $file );
	}

	/**
	 * The static tree's folder for a URL's host, as store_static() names it:
	 * the host with a non-default port kept (`localhost:8188` is stored
	 * under `localhost8188`). Null when the tree or the host is missing.
	 *
	 * @param string $url Absolute URL.
	 */
	private static function static_dir_for_url( string $url ): ?string {
		if ( ! defined( 'XSPEED_CACHE_STATIC_DIR' ) ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host ) {
			return null;
		}
		$port   = (int) ( $parts['port'] ?? 0 );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( $port > 0 && ! ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) ) {
			$host .= ':' . $port;
		}
		$host = Cache::static_host_dir( $host );
		return '' === $host ? null : rtrim( XSPEED_CACHE_STATIC_DIR, '/' ) . '/' . $host;
	}

	/** The page TTL the Cache expiry setting asks for, in seconds. */
	private static function default_ttl(): int {
		$opts = Settings_Manager::get( 'cache' );
		return max( 1, (int) ( $opts['cache_expiry'] ?? \XSpeed\Modules\Cache\CacheModule::DEFAULT_EXPIRY_HOURS ) ) * HOUR_IN_SECONDS;
	}

	/**
	 * How long a minified asset may sit unused before collection.
	 *
	 * Deliberately long: an edge can keep HTML after its local copy is gone.
	 * Rendered assets refresh their mtime at most once a day.
	 *
	 * Age ALONE is not a liveness test, and this docblock used to claim it
	 * was safe because "a live one is regenerated (once) a month after it was
	 * built". That is wrong: regeneration only happens on a cache MISS, when
	 * PHP runs the enqueue pipeline. On a HIT PHP never boots, so nothing
	 * regenerates and the page keeps serving a dead link — the mitigation
	 * failed precisely on the well-cached sites it was meant to protect.
	 * `is_referenced()` is the actual guard; this max-age only decides when
	 * an UNREFERENCED file is collected. (#190)
	 *
	 * A static page can outlive its TTL while cron is delayed, then refill
	 * an edge immediately before retirement. retain_page_assets() refreshes
	 * only that page's linked outputs before removing the HTML, restarting
	 * this grace even when the last PHP render was months ago. The maximum
	 * supported TTL covers old settings and other blogs sharing min/.
	 *
	 * A filter returning <= 0 disables the min/ phase rather than deleting
	 * everything — "no max age" is the safer reading of an unset value.
	 */
	public static function asset_max_age(): int {
		$page_ttl = \XSpeed\Modules\Cache\CacheModule::MAX_EXPIRY_HOURS * HOUR_IN_SECONDS;

		/**
		 * Filter the max-age (seconds) for minified/combined assets.
		 *
		 * @param int $max_age Default two maximum supported page lifetimes
		 *                     plus one day (at least 30 days).
		 */
		return (int) apply_filters( 'xspeed_gc_asset_max_age', max( 30 * DAY_IN_SECONDS, 2 * $page_ttl + DAY_IN_SECONDS ) );
	}

	/** Candidate files a single run may examine. */
	public static function budget(): int {
		/**
		 * Filter the per-run cap on files examined.
		 *
		 * The sweep stops once this many candidates have been looked at and
		 * resumes from the same point on the next run, so a site with
		 * hundreds of thousands of entries can't blow the cron timeout.
		 *
		 * @param int $budget Default 5000.
		 */
		return max( 1, (int) apply_filters( 'xspeed_gc_budget', self::DEFAULT_BUDGET ) );
	}

	/**
	 * Run one bounded sweep.
	 *
	 * @param string $cause Who asked, for the activity log.
	 * @return int Files removed (parents only; .meta/.br siblings are not
	 *             counted, matching purge_all()).
	 */
	public static function run( string $cause = 'scheduled' ): int {
		$budget  = self::budget();
		$cursor  = self::read_cursor();
		$removed = 0;

		// Rebuild the "which assets are still linked" index per run. Memoized
		// within a run (a sweep examines many files), but never across runs —
		// pages are written and purged between ticks, and a stale index would
		// either protect an orphan forever or, worse, fail to protect a live
		// asset. (#190)
		self::reset_reference_index();

		// Resolve the global TTL once — Settings_Manager::get() is cheap but
		// this runs per candidate otherwise.
		$default_ttl = self::default_ttl();
		$asset_ttl   = self::asset_max_age();
		$now         = time();

		// Start at the phase we paused in and carry on round the list. Each
		// completed phase resets the cursor and moves to the next; when the
		// last one completes we wrap back to the first, so the next run
		// starts a fresh cycle.
		$start = array_search( $cursor['phase'], self::PHASES, true );
		$start = false === $start ? 0 : (int) $start;
		$after = (string) $cursor['after'];

		for ( $i = $start; $i < count( self::PHASES ); $i++ ) {
			$phase = self::PHASES[ $i ];

			if ( 'min' === $phase && $asset_ttl <= 0 ) {
				$after = '';
				continue;
			}

			list( $phase_removed, $stopped_at ) = self::sweep_phase( $phase, $after, $budget, $now, $default_ttl, $asset_ttl );
			$removed += $phase_removed;

			if ( '' !== $stopped_at ) {
				// Budget spent mid-phase — remember where to pick up.
				self::write_cursor( $phase, $stopped_at );
				self::finish( $removed, $cause );
				return $removed;
			}

			// Phase complete. The static tree can now be pruned of the
			// directories the sweep emptied — safe only once the whole tree
			// has been walked, and bounded because it happens at most once
			// per full cycle.
			if ( 'static' === $phase && defined( 'XSPEED_CACHE_STATIC_DIR' ) ) {
				self::prune_empty_dirs( XSPEED_CACHE_STATIC_DIR );
			}

			$after = '';
		}

		// Full cycle done — rewind to the first phase.
		self::write_cursor( self::PHASES[0], '' );
		self::finish( $removed, $cause );
		return $removed;
	}

	/**
	 * Sweep one phase.
	 *
	 * @param string $phase       One of self::PHASES.
	 * @param string $after       Resume point (absolute path) or ''.
	 * @param int    $budget      Remaining candidate budget, decremented.
	 * @param int    $now         Run timestamp.
	 * @param int    $default_ttl Global page TTL in seconds.
	 * @param int    $asset_ttl   Minified-asset max-age in seconds.
	 * @return array{0:int,1:string} Removed count, and the path the sweep
	 *                               stopped at ('' when the phase finished).
	 */
	private static function sweep_phase( string $phase, string $after, int &$budget, int $now, int $default_ttl, int $asset_ttl, ?string $root = null ): array {
		$root = null === $root ? self::phase_root( $phase ) : $root;
		if ( null === $root || ! is_dir( $root ) ) {
			return array( 0, '' );
		}

		$removed = 0;

		// Every phase descends now. The flat phase used to walk only the top
		// level, back when entries lived directly in XSPEED_CACHE_DIR — but
		// per-site buckets moved every entry one level down (or two, for a
		// subdirectory-multisite subsite), so a non-recursive walk stopped
		// seeing the only layout that exists and GC silently expired nothing.
		// On single sites too: their entries are bucketed under the host as
		// well. is_candidate() is what keeps min/ and rest/ out, so recursing
		// here does not pull them in. (QA B1 on #166)
		foreach ( self::files( $root, true ) as $path ) {
			// Cheap name test first: a non-candidate costs no stat and no
			// budget. Everything else in these directories (index.php,
			// .meta, .br, .mobile-separate, the hits log) is either a
			// sibling collected with its parent or must never be touched.
			if ( ! self::is_candidate( $phase, $path ) ) {
				continue;
			}
			// Skip everything already handled in an earlier run. String
			// compare only — self::files() yields in a stable sorted order.
			if ( '' !== $after && strcmp( $path, $after ) <= 0 ) {
				continue;
			}
			if ( $budget <= 0 ) {
				// Paused before examining $path. $after is the last candidate
				// we did examine, which is exactly where to resume.
				return array( $removed, $after );
			}
			--$budget;
			$after = $path;

			$max_age = 'min' === $phase ? $asset_ttl : self::page_max_age( $phase, $path, $default_ttl );
			if ( ! self::is_stale( $path, $now, $max_age ) ) {
				if ( 'min' !== $phase && self::links_missing_builder_asset( $path ) ) {
					if ( self::delete_entry( $path ) ) {
						++$removed;
					}
				}
				continue;
			}

			// A manifest is never linked from a page, so the reference index
			// has nothing to say about it. It goes only when it can no longer
			// be used: its source is gone, or the output it names is.
			if ( 'min' === $phase && '.json' === substr( $path, -5 ) ) {
				if ( self::manifest_is_orphan( $path ) ) {
					wp_delete_file( $path );
					++$removed;
				}
				continue;
			}

			// An asset a live cached page still links to is NOT collectable,
			// however old it is. Age is a hint about orphanhood; this is the
			// fact. Without it GC deleted files every cached page pointed at
			// and left the pages in place, so the site served 200s full of
			// 404s. (#190)
			$deleted = 'min' === $phase
				? Asset_Combiner::with_asset_lock( $path, static function () use ( $path, $now, $max_age ): bool {
					if ( self::is_referenced( $path ) ) { return false; }
					clearstatcache( true, $path );
					return self::is_stale( $path, $now, $max_age ) && self::delete_entry( $path, true );
				} )
				: self::delete_entry( $path );
			if ( $deleted ) {
				++$removed;
			}
		}

		return array( $removed, '' );
	}

	/** Absolute root directory for a phase, or null when undefined. */
	private static function phase_root( string $phase ): ?string {
		switch ( $phase ) {
			case 'flat':
				return defined( 'XSPEED_CACHE_DIR' ) ? XSPEED_CACHE_DIR : null;
			case 'static':
				return defined( 'XSPEED_CACHE_STATIC_DIR' ) ? XSPEED_CACHE_STATIC_DIR : null;
			case 'min':
				return defined( 'XSPEED_CACHE_DIR' ) ? XSPEED_CACHE_DIR . '/min' : null;
		}
		return null;
	}

	/**
	 * Is this file one the given phase collects?
	 *
	 * The flat phase deliberately ignores subdirectories — min/ and rest/
	 * live under XSPEED_CACHE_DIR and have their own rules (or none).
	 */
	private static function is_candidate( string $phase, string $path ): bool {
		$name = basename( $path );
		switch ( $phase ) {
			case 'flat':
				/*
				 * Flat entries live in a per-site bucket since #6:
				 *
				 *   <cache>/<host>/<md5>.html            single site, main blog
				 *   <cache>/<host>/<prefix>/<md5>.html   subdirectory subsite
				 *
				 * Both depths must be accepted — the two-level form is where a
				 * subdirectory-multisite subsite's pages live, and accepting
				 * only one level left them uncollectable. The legacy top-level
				 * layout stays accepted so entries written before #6 still age
				 * out instead of lingering forever. (QA B1 on #166)
				 *
				 * Depth alone is not the guard against min/ and rest/: those
				 * are excluded at the shared root because the sweep now
				 * recurses and would otherwise treat their contents as pages.
				 */
				if ( '.html' !== substr( $name, -5 ) ) {
					return false;
				}
				$parent = dirname( $path );
				$depth1 = $parent === XSPEED_CACHE_DIR;
				$depth2 = dirname( $parent ) === XSPEED_CACHE_DIR;
				$depth3 = dirname( dirname( $parent ) ) === XSPEED_CACHE_DIR;
				if ( ! $depth1 && ! $depth2 && ! $depth3 ) {
					return false;
				}
				// Only root-level min/ and rest/ are shared stores; a subsite may use either name.
				$relative = ltrim( substr( $path, strlen( XSPEED_CACHE_DIR ) ), '/' );
				$segments = explode( '/', $relative );
				if ( in_array( $segments[0], array( 'min', 'rest' ), true ) ) {
					return false;
				}
				return true;
			case 'static':
				return 'index.html' === $name;
			case 'min':
				if ( '.json' === substr( $name, -5 ) ) {
					$manifests = self::phase_root( 'min' ) . '/' . Asset_Manifest::SUBDIR . '/';
					return 0 === strpos( $path, $manifests );
				}
				return '.css' === substr( $name, -4 ) || '.js' === substr( $name, -3 );
		}
		return false;
	}

	/**
	 * Is this manifest useless now?
	 *
	 * True when its source no longer exists, or when it names a minified
	 * output that is no longer on disk. The second is safe to drop even while
	 * the source lives: the next render rebuilds both. A combine-part
	 * manifest names no output, so only its source decides. An unreadable
	 * manifest is useless by definition.
	 *
	 * @param string $path Absolute manifest path.
	 */
	private static function manifest_is_orphan( string $path ): bool {
		$manifest = Asset_Manifest::read( $path );
		if ( null === $manifest || empty( $manifest['src'] ) || ! is_string( $manifest['src'] ) ) {
			return true;
		}
		if ( ! file_exists( $manifest['src'] ) ) {
			return true;
		}
		$root = self::phase_root( 'min' );
		$key  = isset( $manifest['key'] ) && is_string( $manifest['key'] ) ? $manifest['key'] : '';
		if ( '' === $key || null === $root ) {
			return true;
		}
		$kind = isset( $manifest['kind'] ) && is_string( $manifest['kind'] ) ? $manifest['kind'] : '';
		if ( 'css' === $kind || 'js' === $kind ) {
			return ! file_exists( $root . '/' . $key . '.' . $kind );
		}
		return false;
	}

	/**
	 * Effective max-age for a cached page, in seconds.
	 *
	 * Cache::is_expired() is the read-time gate and is deliberately NOT
	 * reused here: it resolves the per-post override from the *current*
	 * request (Cache_Rules::current_post_id() is null in cron) and runs the
	 * `xspeed_cache_max_age` filter, whose Pro listeners branch on
	 * is_404()/is_feed() of the request being served. Both are meaningless
	 * on a cron tick and would mis-age every entry.
	 *
	 * The authoritative per-entry value is the `ttl` written into the .meta
	 * sidecar at store time (Cache::write_meta), which is exactly the
	 * resolved max-age for that entry — that is what feeds and 404s carry.
	 * Entries with the default TTL write no sidecar, hence the fallback.
	 *
	 * The static tree never has a .meta: store_static() only runs for plain
	 * 200 text/html, so the global TTL is always correct there.
	 */
	private static function page_max_age( string $phase, string $path, int $default_ttl ): int {
		if ( 'static' === $phase ) {
			// A nonce-bearing page records its own deadline when written: the
			// nonce dies on WordPress's schedule, not the site's cache
			// lifetime, and this tree is served without PHP so nothing else
			// can enforce it. A site caching for a week would otherwise hand
			// out a dead nonce for six and a half days of it, breaking every
			// anonymous form on the page.
			$expires_file = dirname( $path ) . '/' . Cache::EXPIRES_MARKER;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- sidecar read on a cron sweep; WP_Filesystem is not loaded here.
			$expires = is_readable( $expires_file ) ? (int) @file_get_contents( $expires_file ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- file may vanish between the check and the read.
			if ( $expires > 0 ) {
				$mtime = @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false is handled below.
				// Express the deadline as an age, since the caller compares
				// against the file's own mtime. A file already past its
				// deadline gets 0, which expires it on this sweep.
				return ( false !== $mtime ) ? max( 0, $expires - $mtime ) : 0;
			}

			return $default_ttl;
		}
		if ( 'flat' !== $phase ) {
			return $default_ttl;
		}
		// Read the sidecar NEXT TO THE FILE. Cache::read_meta() rebuilds the
		// path from the key via cache_meta_for(), which resolves against the
		// CURRENT request's site bucket — wrong for a cron sweep walking
		// every site's entries, and wrong for the legacy top-level layout.
		// The sidecar is always `<file>.meta`, so derive it directly. (#6)
		$meta_file = substr( $path, 0, -5 ) . '.meta';
		$ttl       = 0;
		if ( is_file( $meta_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own cache sidecar; WP_Filesystem needs admin credentials unavailable during cron.
			$raw = (string) @file_get_contents( $meta_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable sidecar just means "use the global TTL".
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) && isset( $decoded['ttl'] ) ) {
				$ttl = (int) $decoded['ttl'];
			}
		}
		return $ttl > 0 ? $ttl : $default_ttl;
	}

	/**
	 * Age test. A file that vanished between the scan and here (a concurrent
	 * purge, a parallel cron) is not stale — there is nothing to delete.
	 * A future mtime (clock skew, rsync -t from a fast host) reads as age 0,
	 * so it is kept rather than collected.
	 */
	private static function is_stale( string $path, int $now, int $max_age ): bool {
		if ( $max_age <= 0 ) {
			return false;
		}
		clearstatcache( true, $path );
		$mtime = @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- file may have been removed concurrently; false is handled below.
		if ( false === $mtime ) {
			return false;
		}
		return ( $now - (int) $mtime ) > $max_age;
	}

	/**
	 * Asset paths (relative to `min/`) that some cached page still links to.
	 *
	 * Built once per run and memoized: a sweep examines up to `budget()`
	 * files, and re-reading every cached page for each of them would turn a
	 * cheap cron tick into an O(assets x pages) crawl.
	 *
	 * Scans BOTH cache trees. The static tree is served by nginx without ever
	 * running PHP, so a page there can outlive any invalidation we do in PHP —
	 * missing it would leave exactly the 404s this fix exists to prevent, on
	 * the fastest path.
	 *
	 * @var array<string,true>|null
	 */
	private static $referenced = null;

	/** Forget the memo — the next run rebuilds it. */
	public static function reset_reference_index(): void {
		self::$referenced     = null;
		self::$builder_roots  = null;
		self::$builder_exists = array();
	}

	/**
	 * URL path prefix => folder, for the builder folders that exist on this
	 * install. Memoized per run.
	 *
	 * @var array<string,string>|null
	 */
	private static $builder_roots = null;

	/**
	 * Whether each builder file checked this run exists.
	 *
	 * @var array<string,bool>
	 */
	private static $builder_exists = array();

	/**
	 * Does this cached page link a builder file that is no longer on disk?
	 *
	 * Reads the page, so it runs only from the collector, never while a
	 * page is served, and only on installs that have a builder folder.
	 *
	 * @param string $path Absolute path to a cached page.
	 */
	private static function links_missing_builder_asset( string $path ): bool {
		if ( null === self::$builder_roots ) {
			self::$builder_roots = array();
			$base                = defined( 'WP_CONTENT_DIR' ) ? rtrim( WP_CONTENT_DIR, '/' ) : '';
			$url_path            = rtrim( (string) wp_parse_url( content_url(), PHP_URL_PATH ), '/' );
			foreach ( self::BUILDER_ASSET_DIRS as $dir ) {
				if ( '' !== $base && is_dir( $base . '/' . $dir ) ) {
					self::$builder_roots[ $url_path . '/' . $dir . '/' ] = $base . '/' . $dir;
				}
			}
		}
		if ( ! self::$builder_roots ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own cache file; WP_Filesystem is unavailable in cron context.
		$html = (string) @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a concurrent purge can unlink mid-walk; '' is handled.
		if ( '' === $html ) {
			return false;
		}

		foreach ( self::$builder_roots as $prefix => $dir ) {
			if ( false === strpos( $html, $prefix ) ) {
				continue;
			}
			if ( ! preg_match_all( '~' . preg_quote( $prefix, '~' ) . '([^"\'\s?#<>()]+\.(?:css|js))~', $html, $m ) ) {
				continue;
			}
			foreach ( array_unique( $m[1] ) as $rel ) {
				// A page is not trusted to name a path outside the folder.
				if ( false !== strpos( $rel, '..' ) ) {
					continue;
				}
				$file = $dir . '/' . $rel;
				if ( ! isset( self::$builder_exists[ $file ] ) ) {
					self::$builder_exists[ $file ] = file_exists( $file );
				}
				if ( ! self::$builder_exists[ $file ] ) {
					return true;
				}
			}
		}

		return false;
	}

	/** Generated asset paths relative to min/, shared by retention and GC. */
	private static function asset_references( string $html ): array {
		preg_match_all( '#/cache/xspeed/min/([^"\'\s?>]+\.(?:css|js))#', $html, $matches );
		return array_unique( $matches[1] );
	}

	/**
	 * Protect links before withdrawing locally serveable HTML.
	 *
	 * Static rewrites can refill an edge from overdue HTML right up to its
	 * removal. Start a fresh asset grace here, not at its last PHP render.
	 * If we cannot read or protect a retirement, leave its HTML as evidence
	 * for the collector to fail closed on a later request too.
	 */
	public static function retain_page_assets( string $path ): bool {
		if ( '.html' !== substr( $path, -5 ) || ! is_file( $path ) ) {
			return true;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our cached HTML during purge/cron; WP_Filesystem needs admin context.
		$html = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure refuses retirement.
		if ( false === $html ) {
			return false;
		}
		$references = self::asset_references( $html );
		if ( ! $references ) {
			return true;
		}
		$min  = Minifier::min_dir();
		$root = realpath( $min );
		if ( false === $root ) {
			// No assets folder means no linked file to keep. An unsearchable
			// ancestor cannot prove the folder is absent, so that refuses.
			return ! file_exists( $min ) && self::directory_path_searchable( dirname( $min ) );
		}
		$now = time();
		foreach ( $references as $rel ) {
			// Nearly every page links the same files, so a purge of thousands
			// of pages resolved, locked and touched each one thousands of
			// times: 5 to 8 s for 3,000 pages, against 0.6 s before #1066.
			// A file this request touched in the last minute already has a
			// fresh grace, and the minute is nothing against that grace.
			// The file's own mtime must still show that touch: a file put
			// back or replaced since then is touched again. One stat is far
			// cheaper than the lock and touch it saves.
			$seen = $root . '/' . $rel;
			if ( isset( self::$retained[ $seen ] ) && $now - self::$retained[ $seen ] < MINUTE_IN_SECONDS ) {
				clearstatcache( true, $seen );
				if ( @filemtime( $seen ) >= self::$retained[ $seen ] ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file is touched (and refused) below.
					continue;
				}
			}
			$file = realpath( $seen );
			if ( false === $file ) {
				// Distinguish a missing output from an inaccessible parent.
				if ( ! self::directory_path_searchable( dirname( $root . '/' . $rel ) ) ) {
					return false;
				}
				continue;
			}
			// Cached markup is not authority to touch files outside min/.
			if ( 0 !== strpos( $file, $root . DIRECTORY_SEPARATOR ) ) {
				continue;
			}
			if ( ! Asset_Combiner::mark_in_use( $file, true ) ) {
				return false;
			}
			self::$retained[ $seen ] = $now;
		}
		return true;
	}

	/** @var array<string,int> Linked files this request touched, with when. */
	private static array $retained = array();

	/**
	 * A failed child stat cannot prove absence under an unsearchable ancestor.
	 *
	 * The nearest folder that exists decides. Statting it already searched
	 * every folder above it, and walking on to / statted folders outside
	 * open_basedir, which logged a warning for each one on every run and
	 * every page retirement (#1017).
	 */
	private static function directory_path_searchable( string $dir ): bool {
		while ( ! is_dir( $dir ) ) {
			$parent = dirname( $dir );
			if ( $parent === $dir ) {
				return true;
			}
			$dir = $parent;
		}
		return is_executable( $dir );
	}

	/**
	 * Is this asset linked from any cached page?
	 *
	 * @param string $path Absolute path to a file under `min/`.
	 */
	private static function is_referenced( string $path ): bool {
		if ( null === self::$referenced ) {
			self::$referenced = self::build_reference_index();
		}

		$min_root = self::phase_root( 'min' );
		if ( null === $min_root ) {
			return false;
		}
		// Compare on the path RELATIVE to min/, which is what a page's URL
		// carries — absolute paths differ between the cache dir and the URL.
		$rel = ltrim( str_replace( $min_root, '', $path ), '/' );

		return isset( self::$referenced['*'] ) || isset( self::$referenced[ $rel ] );
	}

	/**
	 * Read every cached page once and collect the assets they reference.
	 *
	 * @return array<string,true> Keys are paths relative to `min/`.
	 */
	private static function build_reference_index(): array {
		$found = array();

		foreach ( array( 'flat', 'static' ) as $phase ) {
			$root = self::phase_root( $phase );
			if ( null === $root ) {
				continue;
			}
			if ( ! self::directory_path_searchable( $root ) ) {
				$found['*'] = true;
				continue;
			}
			if ( ! is_dir( $root ) ) {
				continue;
			}
			$complete = true;
			foreach ( self::files( $root, true, $complete ) as $file ) {
				if ( ! self::is_candidate( $phase, $file ) ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own cache file; WP_Filesystem is unavailable in cron context.
				$html = @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable HTML makes references unknown.
				if ( false === $html ) {
					$found['*'] = true;
					continue;
				}
				foreach ( self::asset_references( $html ) as $rel ) {
					$found[ $rel ] = true;
				}
			}
			if ( ! $complete ) {
				$found['*'] = true;
			}
		}

		return $found;
	}

	/**
	 * Delete a cache entry and every sibling that only exists because of it,
	 * so the sweep never creates the orphans it is there to remove.
	 */
	private static function delete_entry( string $path, bool $owned = false ): bool {
		if ( ! $owned ) { return Asset_Combiner::with_asset_lock( $path, static fn () => self::delete_entry( $path, true ) ); }
		clearstatcache( true, $path );
		if ( ! is_file( $path ) ) { return false; }
		if ( ! self::retain_page_assets( $path ) ) {
			return false;
		}
		wp_delete_file( $path );
		clearstatcache( true, $path );
		if ( file_exists( $path ) ) {
			// The body survived, so its metadata and compressed copies stay with it.
			return false;
		}
		self::delete_siblings( $path );

		// Deleting an asset and invalidating the pages that embed it are ONE
		// operation, so the two caches can never disagree. is_referenced()
		// already keeps a linked asset alive, so this is the belt to that
		// braces: it covers the races the index cannot see — a page written
		// after the index was built, or a reference in a form the scan did
		// not match. Without it, any gap between the two caches shows up as a
		// 200 page full of 404s. (#190 AC2)
		$min_root = self::phase_root( 'min' );
		if ( null !== $min_root && 0 === strpos( $path, $min_root . '/' ) ) {
			self::purge_pages_referencing( ltrim( str_replace( $min_root, '', $path ), '/' ) );
		}
		clearstatcache( true, $path );
		return ! file_exists( $path );
	}

	/**
	 * The files that exist only because of $path:
	 *
	 *   <md5>.html    → <md5>.meta, <md5>.html.br, <md5>.html.br.size
	 *   index.html    → index.html.br, index.html.br.size, the expires marker
	 *   <key>.css/js  → its .br and .br.size, if any
	 *
	 * The marker and the size record were missed once, which left every
	 * nonce page's folder non-empty so prune_empty_dirs() could never remove
	 * it (#636).
	 */
	private static function delete_siblings( string $path ): void {
		$siblings = array( $path . '.br', $path . '.br.size', $path . '.generation' );
		if ( '.html' === substr( $path, -5 ) ) {
			$siblings[] = substr( $path, 0, -5 ) . '.meta';
		}
		if ( 'index.html' === basename( $path ) ) {
			$siblings[] = dirname( $path ) . '/' . Cache::EXPIRES_MARKER;
		}
		foreach ( $siblings as $sibling ) {
			if ( file_exists( $sibling ) ) {
				wp_delete_file( $sibling );
			}
		}
	}

	/**
	 * Remove every cached page that links to the given asset.
	 *
	 * Walks both trees: the static one is served by nginx without PHP, so a
	 * page left there keeps serving the dead link no matter what the flat
	 * cache says.
	 *
	 * @param string $rel Asset path relative to `min/`.
	 */
	private static function purge_pages_referencing( string $rel ): void {
		if ( '' === $rel ) {
			return;
		}

		foreach ( array( 'flat', 'static' ) as $phase ) {
			$root = self::phase_root( $phase );
			if ( null === $root || ! is_dir( $root ) ) {
				continue;
			}
			$complete = true;
			foreach ( self::files( $root, true, $complete ) as $file ) {
				if ( ! self::is_candidate( $phase, $file ) ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own cache file; WP_Filesystem is unavailable in cron context.
				$html = (string) @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- concurrent purge can unlink mid-walk.
				if ( '' === $html || false === strpos( $html, $rel ) ) {
					continue;
				}

				self::delete_entry( $file );
			}
		}
	}

	/**
	 * Yield every file under $dir, depth-first, in a stable order.
	 *
	 * Stable matters: the resume cursor is a path comparison, so two runs
	 * must agree on the sequence. scandir() sorts by default; the explicit
	 * recursion keeps directories and files interleaved in that same order.
	 *
	 * @param string $dir       Directory to walk.
	 * @param bool   $recursive Descend into subdirectories.
	 * @return \Generator<string>
	 */
	private static function files( string $dir, bool $recursive = true, ?bool &$complete = null ): \Generator {
		if ( ! is_executable( $dir ) ) {
			// A folder a purge removed mid-walk holds nothing to miss. (#1128)
			clearstatcache( true, $dir );
			if ( file_exists( $dir ) || ! self::directory_path_searchable( dirname( $dir ) ) ) {
				$complete = false;
			}
			return;
		}
		$entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable directory is not fatal; empty walk is the right answer.
		if ( false === $entries ) {
			// A folder a purge removed mid-walk holds nothing to miss. (#1128)
			clearstatcache( true, $dir );
			if ( file_exists( $dir ) || ! self::directory_path_searchable( dirname( $dir ) ) ) {
				$complete = false;
			}
			return;
		}
		// Walk in the order the resume cursor compares paths: a directory
		// sorts as `name/`, so `news-2/…` comes before `news/…`, as strcmp()
		// has it. scandir() order put `news/` first, and a run paused inside
		// it skipped `news-2/` for a whole cycle. (#645)
		$keyed = array();
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$keyed[ $entry . ( is_dir( $dir . '/' . $entry ) ? '/' : '' ) ] = $entry;
		}
		ksort( $keyed, SORT_STRING );
		foreach ( $keyed as $entry ) {
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) ) {
				if ( $recursive ) {
					yield from self::files( $path, true, $complete );
				}
				continue;
			}
			yield $path;
		}
	}

	/**
	 * Remove directories the sweep emptied, bottom-up. Returns true when
	 * $dir itself is now gone. The root is kept — nginx's access_log target
	 * and the silence file live beside it and callers assume it exists.
	 */
	private static function prune_empty_dirs( string $root ): void {
		$entries = @scandir( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see files().
		if ( false === $entries ) {
			return;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $root . '/' . $entry;
			if ( is_dir( $path ) ) {
				self::prune_empty_dirs( $path );
				// Best-effort: a non-empty directory simply refuses.
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- mirrors Cache::rmtree_html(); WP_Filesystem needs admin credentials unavailable on a cron tick.
				@rmdir( $path );
			}
		}
	}

	/** Persisted resume point: which phase, and the last path examined. */
	private static function read_cursor(): array {
		$stored = get_option( self::CURSOR_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$phase = isset( $stored['phase'] ) && in_array( $stored['phase'], self::PHASES, true )
			? (string) $stored['phase']
			: self::PHASES[0];

		return array(
			'phase' => $phase,
			'after' => isset( $stored['after'] ) && is_string( $stored['after'] ) ? $stored['after'] : '',
		);
	}

	private static function write_cursor( string $phase, string $after ): void {
		$value = array(
			'phase' => $phase,
			'after' => $after,
		);
		if ( false === get_option( self::CURSOR_OPTION, false ) ) {
			add_option( self::CURSOR_OPTION, $value, '', 'no' );
			return;
		}
		update_option( self::CURSOR_OPTION, $value );
	}

	/**
	 * Record the run so the Cache section can show it without SSH, and drop
	 * the memoized inventory when anything actually went away.
	 */
	private static function finish( int $removed, string $cause ): void {
		$stats = Cache::get_stats_option();
		Cache::update_stats(
			array(
				'last_gc'          => time(),
				'gc_removed'       => $removed,
				'gc_removed_total' => (int) ( $stats['gc_removed_total'] ?? 0 ) + $removed,
			)
		);

		if ( $removed < 1 ) {
			return;
		}

		Cache_Inventory::invalidate();

		Activity_Log::record(
			'cache_purged',
			sprintf(
				/* translators: 1: cause of the sweep, 2: number of files removed. */
				__( 'Cache garbage collection (%1$s) — %2$d expired file(s) removed', 'xspeed' ),
				$cause,
				$removed
			),
			Activity_Log::INFO
		);
	}
}
