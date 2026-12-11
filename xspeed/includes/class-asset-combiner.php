<?php
/**
 * Asset_Combiner — concatenates enqueued local CSS / JS into a single
 * combined file per type. Hooked from LegacyMinifier when the
 * `combine_css` / `combine_js` toggles are on.
 *
 * Algorithm (CSS):
 *   1. wp_enqueue_scripts @ 999 — walk WP_Styles->queue, partition into
 *      local + external. External (full http(s):// to other origins,
 *      data: URIs, protocol-relative pointing elsewhere) stay enqueued
 *      as-is; local handles get pulled out of the queue.
 *   2. Build the cache key from the version, home_url() and each part's
 *      content key (combined_key()). When the combined file already
 *      exists for that key, skip generation.
 *   3. Otherwise: read each source body, resolve recursive @import
 *      statements (depth-limited), rewrite url(...) paths to absolute,
 *      concat with a small `/* xspeed: HANDLE *​/` header per chunk for
 *      debug-traceability, write to XSPEED_CACHE_DIR/min/combined/.
 *   4. Register the combined file as a single new handle
 *      `xspeed-combined-css` and re-add it to the queue. The original
 *      handles stay registered (so other plugins that look them up
 *      still find their metadata) but are pulled from the queue —
 *      they won't print <link> tags.
 *
 * JS path is the same, minus @import (no JS analogue) and url()
 * rewriting (JS strings are too varied to safely rewrite). External
 * + async + deferred scripts (deferred via WP_Scripts->add_data
 * 'strategy' OR the script_loader_tag filter from Minify_Filters)
 * stay un-combined.
 *
 * Cache lives in {$min_dir}/combined/ — separate from the per-file
 * minify cache so purge can target them independently if needed.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Asset_Combiner {

	public const MAX_IMPORT_DEPTH = 3;

	/**
	 * Path to the combine cache dir. Created on first write.
	 */
	public static function cache_dir(): string {
		return trailingslashit( XSPEED_CACHE_DIR ) . 'min/combined';
	}

	/**
	 * URL prefix matching cache_dir(). Built from content_url, not by
	 * string-replacing filesystem paths (see class-minifier.php for the
	 * same rationale).
	 *
	 * The scheme is forced to match the page's — `content_url()` derives
	 * its scheme from `is_ssl()`, which returns false behind a TLS-
	 * terminating reverse proxy / load balancer (common on managed hosts),
	 * so it can hand back an `http://` URL on an `https` page. The browser
	 * then blocks the combined stylesheet as mixed content and the whole
	 * page renders unstyled. Re-scheme the URL to the site's actual scheme
	 * so the <link> always matches the page. (FBS-83633)
	 */
	public static function cache_url(): string {
		$url = trailingslashit( content_url( 'cache/xspeed' ) ) . 'min/combined';
		// Match the site's registered scheme (home_url), NOT is_ssl() —
		// which set_url_scheme() would consult with no explicit scheme, and
		// which is the very signal that misreports behind a proxy.
		$scheme = wp_parse_url( home_url(), PHP_URL_SCHEME ) ?: 'https';
		return set_url_scheme( $url, $scheme );
	}

	/**
	 * Combine local enqueued styles into one file.
	 *
	 * @deprecated Superseded by Css_Combine_Buffer, which combines the
	 * finished HTML instead of the enqueue queue. This path is no longer
	 * hooked: whatever it wrote at priority 999, WordPress edited afterwards —
	 * core's wp_maybe_inline_styles() inlines any queued handle with a `path`
	 * and blanks its src, which discarded the combined URL and took the sheets
	 * this method had already blanked with it. See Css_Combine_Buffer's header
	 * for the live trace. (#195)
	 *
	 * Kept callable because tests/e2e/48- and 49- drive it directly to pin the
	 * FBS-83114/83116/83633/83653 regressions. Remove once those specs are
	 * ported onto the buffer engine.
	 */
	public static function combine_styles(): void {
		global $wp_styles;
		if ( ! $wp_styles instanceof \WP_Styles || empty( $wp_styles->queue ) ) {
			return;
		}

		// Group combinable handles by media type. Historically every sheet
		// whose media wasn't all/screen was dropped from combining — but on
		// page-builder sites (Elementor + Essential Addons + BetterDocs) a large
		// share of the stylesheets carry responsive/print media, so dropping
		// them starved the `all` bucket below the 2-handle floor and the whole
		// combine step silently no-op'd (the page shipped 60 separate <link>s
		// even with combine_css ON). Instead we bucket PER media type and emit
		// one combined file per group with the correct `media` attribute, so
		// nothing is dropped and the combinable majority always merges. (FBS-83653)
		$buckets = self::collect_local_handles( $wp_styles );
		foreach ( $buckets as $media => $bucket ) {
			if ( count( $bucket ) < 2 ) {
				continue; // nothing to gain from combining a single file in this group.
			}
			self::combine_media_group( $wp_styles, $media, $bucket );
		}
	}

	/**
	 * Combine one media group's handles into a single stylesheet and wire it
	 * onto the group's carrier handle.
	 *
	 * @param string                     $media  The media attribute for this group ('all', 'print', …).
	 * @param array<string,array<mixed>> $bucket handle => info map.
	 */
	private static function combine_media_group( \WP_Styles $wp_styles, string $media, array $bucket ): void {
		if ( ! Minifier::min_dir_writable() ) {
			return;
		}
		$key = self::cache_key( $bucket, 'css' );
		$dir = self::cache_dir();
		$out_file = $dir . '/combined-' . $key . '.css';
		$out_url  = self::cache_url() . '/combined-' . $key . '.css';

		$generation = Minifier::purge_stamp();
		if ( ! file_exists( $out_file ) || Minifier::predates_purge( $out_file ) ) {
			self::ensure_dir( $dir );
			$contents = '';
			foreach ( $bucket as $handle => $info ) {
				$body      = self::read_or_null( $info['path'] );
				if ( null === $body ) { return; }
				if ( '' === $body ) {
					continue;
				}
				$body      = self::resolve_imports( $body, $info['url'], 0 );
				$body      = self::rewrite_url_paths( $body, $info['url'] );
				// No per-handle banner comment: it is a debugging aid with no
				// runtime value, and the minifier below preserves a comment
				// that opens a chunk, so each one survived as a `/* xspeed */`
				// stub that Lighthouse still counts as removable bytes.
				// The handle list lives in the cache key, not in the payload.
				$contents .= $body . "\n";
			}

			// Minify the JOIN, not just the parts (issue #331).
			//
			// Every input arrives here already minified, but the join itself
			// is not: a `/* xspeed: <handle> */` banner per part, a newline
			// after each, and whatever non-bang comments the sources kept.
			// Nothing downstream removes them — Minifier::rewrite_style()
			// deliberately skips anything under /cache/xspeed/ (re-minifying
			// our own output produced a second hash whose URL 404'd after a
			// purge), so this file was the end of the line and shipped as-is.
			//
			// The visible cost was small (~2 KB) but the scoring cost was not:
			// Lighthouse's `unminified-css` is near-binary, so one failing
			// file drops the audit to 0.5 — and the only offender on the page
			// was the artifact we generated, which then docked the site on
			// xSpeed Scan's own A2 check while the UI reported minify as on.
			$contents = self::minify_css_body( $contents );

			// Atomic: a concurrent render sees the whole file or none of it.
			if ( ! self::publish_asset( $out_file, $contents, $generation ) ) {
				return;
			}
		} else {
			if ( ! self::mark_in_use( $out_file ) ) { return; }
		}

		// Point the FIRST combined handle at the combined file and blank the
		// rest. This is deliberate — we do NOT enqueue a fresh
		// `xspeed-combined-css` handle, because WordPress would print it at
		// the tail of the queue, AFTER any non-combinable stylesheets
		// (media-query sheets like woocommerce-smallscreen, wc-blocks-*,
		// external fonts) that originally sat between/after the combined
		// handles. That reorders the cascade and breaks layout — e.g. the
		// WooCommerce/Astra grid + sidebar widths get overridden by rules
		// that should have lower priority. By reusing the first combined
		// handle's own queue slot for the combined <link>, the merged CSS
		// prints exactly where the earliest source stylesheet used to be,
		// preserving cascade order. (FBS-83114/83116)
		//
		// The remaining combined handles keep their registration + queue
		// membership (src blanked) so their wp_add_inline_style() data still
		// prints — WordPress only emits inline data for handles still in the
		// print queue, and some themes (Astra) attach that dynamic CSS on a
		// hook LATER than this priority-999 pass, so we can't harvest it now.
		// Dropping it is what made "combine CSS break the site".
		// The carrier is the FIRST bucket handle that WordPress hasn't already
		// printed. A block theme (Twenty Twenty-Five, etc.) prints some of its
		// per-block style handles BEFORE this priority-999 pass, marking them
		// `done`; pointing a done handle at the combined file emits no <link>
		// at all — the merged CSS silently vanishes and the whole site renders
		// unstyled. Skipping done handles guarantees the carrier still prints.
		// If every bucket handle is already done, register a dedicated combined
		// handle so the CSS is never lost (cascade tail is far better than no
		// styles). (FBS-83633)
		$done       = (array) $wp_styles->done;
		$carrier_set = false;
		foreach ( $bucket as $handle => $info ) {
			$reg = $wp_styles->registered[ $handle ] ?? null;
			if ( ! $reg instanceof \_WP_Dependency ) {
				continue;
			}
			if ( ! $carrier_set && ! in_array( $handle, $done, true ) ) {
				// Carry the combined file on this (not-yet-printed) handle's slot.
				$reg->src    = $out_url;
				$reg->ver    = $key;
				$reg->args   = $media;
				$carrier_set = true;
			} else {
				// Inline-only carrier: no <link>, keep inline CSS printable.
				$reg->src = false;
				$reg->ver = null;
			}
		}

		// Fallback: every bucket handle was already printed, so no carrier
		// could emit the combined <link>. Register + enqueue a dedicated
		// handle so the merged CSS still loads (appended at the tail — not
		// cascade-ideal, but infinitely better than a fully unstyled page).
		if ( ! $carrier_set ) {
			$combined_handle = 'xspeed-combined-css-' . $media;
			wp_register_style( $combined_handle, $out_url, array(), $key, $media );
			wp_enqueue_style( $combined_handle );
		}
	}

	/**
	 * Combine local enqueued scripts into one file.
	 */
	public static function combine_scripts(): void {
		global $wp_scripts;
		if ( ! $wp_scripts instanceof \WP_Scripts || empty( $wp_scripts->queue ) ) {
			return;
		}

		$bucket = self::collect_local_script_handles( $wp_scripts );
		if ( count( $bucket ) < 2 ) {
			return;
		}

		// Split by print group — head (0) and footer (1) get their own bundle.
		//
		// Carrying everything on ONE carrier meant the whole bucket inherited
		// that handle's placement, and the first handle in dependency order is
		// almost always jquery-core, which WordPress registers with no group
		// data at all — i.e. the HEAD. Every footer script absorbed alongside
		// it was therefore hoisted into the head and executed as one
		// synchronous blob before first paint: correctness-safer than the old
		// forced footer, but render-blocking, and the exact inverse of what a
		// speed plugin should ship. Bucketing by group is the same move
		// combine_styles() already makes for media types. (#289, PR #290 review)
		foreach ( self::split_by_group( $wp_scripts, $bucket ) as $group => $group_bucket ) {
			foreach ( self::split_into_runs( $wp_scripts, (int) $group, $group_bucket ) as $run ) {
				if ( count( $run ) < 2 ) {
					continue; // nothing to gain from combining a single file.
				}
				self::combine_script_group( $wp_scripts, (int) $group, $run );
			}
		}
	}

	/**
	 * Cut a group's bucket wherever a script that stays out of it would
	 * print between two members.
	 *
	 * One bundle per group rides on its first member's slot, so every later
	 * member ran ahead of a script left out in between: a, per-post, b, c ran
	 * as a+b+c, then per-post, and c read page config that did not exist yet
	 * (#999). Each contiguous run gets its own bundle instead, so the page
	 * executes in the order WordPress would print it.
	 *
	 * Async and defer scripts don't cut a run: their place in the queue does
	 * not decide when they execute relative to the synchronous ones.
	 *
	 * @param int                        $group  0 = head, 1 = footer.
	 * @param array<string,array<mixed>> $bucket handle => info map for this group, in dependency order.
	 * @return array<int,array<string,array<mixed>>> Runs, in print order.
	 */
	private static function split_into_runs( \WP_Scripts $wp_scripts, int $group, array $bucket ): array {
		$runs    = array();
		$current = array();
		$done    = (array) $wp_scripts->done;

		foreach ( self::expand_with_deps( $wp_scripts ) as $handle ) {
			if ( isset( $bucket[ $handle ] ) ) {
				$current[ $handle ] = $bucket[ $handle ];
				continue;
			}
			$reg = $wp_scripts->registered[ $handle ] ?? null;
			if ( ! $reg instanceof \_WP_Dependency || '' === (string) ( $reg->src ?? '' ) ) {
				continue; // an alias prints no code.
			}
			if ( in_array( $handle, $done, true ) ) {
				continue; // already ran, ahead of everything still queued.
			}
			$its_group = isset( $wp_scripts->groups[ $handle ] ) ? (int) $wp_scripts->groups[ $handle ] : 0;
			if ( $its_group !== $group ) {
				continue;
			}
			$strategy = $reg->extra['strategy'] ?? '';
			if ( 'async' === $strategy || 'defer' === $strategy ) {
				continue;
			}
			if ( ! empty( $current ) ) {
				$runs[]  = $current;
				$current = array();
			}
		}
		if ( ! empty( $current ) ) {
			$runs[] = $current;
		}

		return $runs;
	}

	/**
	 * Partition a bucket into WordPress's print groups: 0 = head, 1 = footer.
	 *
	 * Reads $wp_scripts->groups, NOT the declared `extra['group']`, because
	 * the declared value is not authoritative: WordPress promotes a
	 * footer-registered dependency of a head script into the head. all_deps()
	 * populates the effective values and prints nothing, so resolving them
	 * here keeps our split consistent with what WordPress would have done on
	 * its own. (PR #290 review)
	 *
	 * @param array<string,array<mixed>> $bucket handle => info map.
	 * @return array<int,array<string,array<mixed>>> group => bucket.
	 */
	private static function split_by_group( \WP_Scripts $wp_scripts, array $bucket ): array {
		// Resolve effective groups for everything queued. Safe to call at
		// wp_enqueue_scripts: it walks dependencies and fills ->groups
		// without emitting a single tag.
		$wp_scripts->all_deps( $wp_scripts->queue, false );

		$groups = array();
		foreach ( $bucket as $handle => $info ) {
			$group = isset( $wp_scripts->groups[ $handle ] ) ? (int) $wp_scripts->groups[ $handle ] : 0;
			$groups[ $group ][ $handle ] = $info;
		}

		return $groups;
	}

	/**
	 * Build and attach one combined file for a single print group.
	 *
	 * @param int                        $group  0 = head, 1 = footer.
	 * @param array<string,array<mixed>> $bucket handle => info map for this group.
	 */
	private static function combine_script_group( \WP_Scripts $wp_scripts, int $group, array $bucket ): void {
		if ( ! Minifier::min_dir_writable() ) {
			return;
		}
		$key = self::cache_key( $bucket, 'js' );
		$dir = self::cache_dir();
		// Group in the filename so a head and a footer bundle can never
		// collide on one cache key.
		$out_file = $dir . '/combined-g' . $group . '-' . $key . '.js';
		$out_url  = self::cache_url() . '/combined-g' . $group . '-' . $key . '.js';

		$generation = Minifier::purge_stamp();
		$replacing = file_exists( $out_file );
		$written   = false;
		if ( ! $replacing || Minifier::predates_purge( $out_file, $generation ) ) {
			self::ensure_dir( $dir );
			$contents = '';
			$complete = true;
			foreach ( $bucket as $handle => $info ) {
				$body = self::read_or_null( $info['path'] );
				if ( null === $body ) {
					// Pages already link this name. A bundle missing a script
					// is worse for them than the one on disk.
					$complete = false;
					break;
				}
				if ( '' === $body ) {
					continue;
				}
				$contents .= "/* xspeed: $handle */\n" . $body . "\n;\n";
			}
			if ( $complete ) {
				$written = self::publish_asset( $out_file, $contents, $generation );
				if ( ! $written ) {
					return;
				}
			}
		}

		// Anything linked here but not written here needs its mtime refreshed,
		// or Cache_GC reads a file the page still uses as abandoned.
		if ( ! $written && ! self::mark_in_use( $out_file ) ) {
			return;
		}

		self::attach_to_carrier( $wp_scripts, $bucket, $out_url, $key );
	}

	/**
	 * carrier handle => the handles whose src it now serves.
	 *
	 * @var array<string,string[]>
	 */
	private static $carriers = array();

	/** Whether the print-time sweep is hooked. */
	private static $late_sweep_hooked = false;

	/** Payload fingerprints already re-homed, so a second sweep is a no-op. */
	private static $rehomed = array();

	/**
	 * Point the combined file at the FIRST not-yet-printed bucket handle and
	 * blank the rest, instead of dequeuing everything and appending a fresh
	 * handle.
	 *
	 * The old approach registered `xspeed-combined-js` with `array()` deps and
	 * a hard-coded `$in_footer = true`, then dequeued the originals. Three
	 * things went wrong with that:
	 *
	 *  1. No dependency edges. The bundle declared no relationship to the
	 *     handles that stayed in the queue (external, async/deferred,
	 *     localized), so WordPress was free to print it in any order relative
	 *     to them.
	 *  2. Forced to the footer. Every head script in the bucket was relocated
	 *     behind any inline <script> in the head or body that expected it.
	 *  3. dequeue() leaves a handle REGISTERED and re-enqueueable, so anything
	 *     enqueuing it later printed it a second time — while its code was
	 *     already inside the bundle.
	 *
	 * Together those produce the reported break: `jquery-core` gets absorbed
	 * into a footer bundle, something still prints `jquery.min.js` in the
	 * head, and the second jQuery replaces the first — discarding every plugin
	 * the bundle had attached to it. `jQuery.fn.waypoint` becomes undefined
	 * even though the library loaded, and Elementor's module layer initialises
	 * twice. Measured on a fixture of that stack: five handles present both
	 * inside the bundle and as their own tag. (#289)
	 *
	 * Carrying the file on an existing handle fixes all three at once — the
	 * merged script keeps that handle's queue position, its dependency edges
	 * and its head/footer placement, and nothing is dequeued so nothing can be
	 * re-enqueued behind our back. This is what combine_styles() has always
	 * done; the JS path never got it.
	 *
	 * @param array<string,array<mixed>> $bucket   handle => info map, in dependency order.
	 * @param string                     $out_url  URL of the combined file.
	 * @param string                     $key      Cache key, used as the version.
	 */
	private static function attach_to_carrier( \WP_Scripts $wp_scripts, array $bucket, string $out_url, string $key ): void {
		$done        = (array) $wp_scripts->done;
		$carrier_set = false;
		$carrier     = '';
		$absorbed    = array();

		foreach ( $bucket as $handle => $info ) {
			$reg = $wp_scripts->registered[ $handle ] ?? null;
			if ( ! $reg instanceof \_WP_Dependency ) {
				continue;
			}

			if ( ! $carrier_set && ! in_array( $handle, $done, true ) ) {
				// Carry the bundle on this handle's slot. Its deps, its queue
				// position and its in_footer flag all stay exactly as the
				// enqueuing plugin set them.
				$reg->src    = $out_url;
				$reg->ver    = $key;
				$carrier     = $handle;
				$carrier_set = true;
				continue;
			}

			// Every other absorbed handle keeps its registration and its queue
			// membership — only the src is blanked, so no second <script src>
			// is emitted while any wp_add_inline_script() / wp_localize_script()
			// data attached to it still prints. Dequeuing instead would drop
			// that data on the floor and leave the handle re-enqueueable.
			$reg->src   = false;
			$reg->ver   = null;
			$absorbed[] = $handle;
		}

		// No carrier means every handle in this bucket had ALREADY printed —
		// so its code has already executed in the browser.
		//
		// Emitting the bundle anyway would re-run all of it, including a
		// second jQuery: precisely the double-execution this method exists to
		// prevent, and deterministic rather than occasional. The CSS path can
		// afford its equivalent fallback because a duplicate stylesheet is
		// merely redundant; a duplicate script re-initialises everything.
		//
		// So we do nothing: the page keeps the individual files it already
		// printed — no combining benefit for this bucket, but correct.
		// (PR #290 review)
		if ( ! $carrier_set ) {
			return;
		}

		// Remember what this carrier swallowed, so a payload attached to an
		// absorbed handle AFTER we ran can still be re-homed onto the bundle
		// at print time. See sweep_late_inline() for why that is needed.
		self::$carriers[ $carrier ] = $absorbed;

		if ( ! self::$late_sweep_hooked ) {
			self::$late_sweep_hooked = true;
			// Priority 0 on both print hooks: ahead of WP emitting the queue,
			// and ahead of Defer_Js rewriting the tags it is about to print.
			add_action( 'wp_print_scripts', array( __CLASS__, 'sweep_late_inline' ), 0 );
			add_action( 'wp_print_footer_scripts', array( __CLASS__, 'sweep_late_inline' ), 0 );
		}
	}

	/**
	 * Script handles already folded into a combined bundle on this request:
	 * each carrier and the handles it absorbed. Dequeuing one of these after
	 * combine_scripts() ran drops its inline data and leaves its code in the
	 * bundle, so callers that trim the queue late must leave them alone.
	 *
	 * @return string[]
	 */
	public static function bundled_handles(): array {
		$out = array();
		foreach ( self::$carriers as $carrier => $absorbed ) {
			$out[] = (string) $carrier;
			foreach ( (array) $absorbed as $handle ) {
				$out[] = (string) $handle;
			}
		}
		return $out;
	}

	/**
	 * Re-home inline payloads that arrived after the bundle was built.
	 *
	 * combine_scripts() runs on wp_enqueue_scripts, and combinable_script_info()
	 * refuses any handle that ALREADY carries inline data — so at that moment a
	 * page builder has attached nothing. Elementor adds elementorFrontendConfig
	 * from Frontend::wp_footer(), thousands of hook-ticks later, onto a handle
	 * whose src we have since blanked.
	 *
	 * That payload is not lost: blanking `src` (rather than dequeuing) leaves
	 * the handle registered, so WordPress still prints it. But it prints at the
	 * ABSORBED handle's queue position, which is behind the carrier — and a
	 * `before` payload exists precisely to run ahead of the code that reads it.
	 * The config therefore landed after the bundle that consumes it, and the
	 * script initialised against an undefined global.
	 *
	 * Moving a late `before` payload onto the carrier restores that contract.
	 * `after` payloads are left alone: their position behind the code is
	 * already correct wherever they print.
	 *
	 * Idempotent by fingerprint, so running on both print hooks is safe. (#246)
	 */
	public static function sweep_late_inline(): void {
		global $wp_scripts;
		if ( ! $wp_scripts instanceof \WP_Scripts || empty( self::$carriers ) ) {
			return;
		}

		foreach ( self::$carriers as $carrier => $absorbed ) {
			if ( ! isset( $wp_scripts->registered[ $carrier ] ) ) {
				continue;
			}
			foreach ( $absorbed as $handle ) {
				$reg = $wp_scripts->registered[ $handle ] ?? null;
				if ( ! $reg instanceof \_WP_Dependency || empty( $reg->extra['before'] ) ) {
					continue;
				}
				if ( ! is_array( $reg->extra['before'] ) ) {
					continue;
				}

				foreach ( $reg->extra['before'] as $payload ) {
					// WP seeds `before` with a leading empty string; skip it
					// rather than emitting a blank <script>.
					if ( ! is_string( $payload ) || '' === trim( $payload ) ) {
						continue;
					}
					$fingerprint = md5( $payload );
					if ( isset( self::$rehomed[ $fingerprint ] ) ) {
						continue;
					}
					self::$rehomed[ $fingerprint ] = true;
					wp_add_inline_script( $carrier, $payload, 'before' );
				}

				// Clear the source so the payload is not ALSO printed at the
				// absorbed handle's own position, after the bundle.
				unset( $reg->extra['before'] );
			}
		}
	}

	/**
	 * Walk WP_Styles->queue, return the handles whose src is a local file we
	 * can safely combine, grouped BY media type so each media gets its own
	 * combined file. Shape:
	 *   [ media => [ handle => [ 'url' => …, 'path' => …, 'mtime' => int, 'src' => … ] ] ].
	 * '' and 'screen' media fold into the 'all' group.
	 */
	private static function collect_local_handles( \WP_Styles $wp_styles ): array {
		$groups = array();
		foreach ( $wp_styles->queue as $handle ) {
			if ( ! isset( $wp_styles->registered[ $handle ] ) ) {
				continue;
			}
			$reg = $wp_styles->registered[ $handle ];
			$src = (string) ( $reg->src ?? '' );
			if ( '' === $src ) {
				continue;
			}
			// Leave WordPress core block styles alone. Block themes (Twenty
			// Twenty-*, and any FSE theme) load per-block CSS conditionally and
			// print/track these handles through their own separated-styles
			// pipeline, often BEFORE this pass. Pulling them into a combined
			// file fights that pipeline and leaves the page unstyled. These are
			// already tiny + conditionally loaded, so there's little to gain.
			// Matches `wp-block-*` handles and any src under wp-includes/blocks/
			// or the block-library dist dir. (FBS-83633)
			if (
				0 === strpos( $handle, 'wp-block-' )
				|| false !== strpos( $src, '/wp-includes/blocks/' )
				|| false !== strpos( $src, '/block-library/' )
			) {
				continue;
			}
			$abs = self::to_absolute_url( $src );
			$info = self::local_info( $abs );
			if ( null === $info ) {
				continue; // external or unresolvable — leave in queue.
			}
			// Bucket by media type. '' and 'screen' fold into 'all' (both mean
			// "the on-screen document"); every other media value (print,
			// max-width queries, …) gets its own group so we can emit one
			// combined file per media with the right attribute — instead of
			// dropping non-'all' sheets and starving the combinable bucket on
			// builder sites. (FBS-83653)
			$media = (string) ( $reg->args ?? 'all' );
			if ( '' === $media || 'screen' === $media ) {
				$media = 'all';
			}
			$groups[ $media ][ $handle ] = $info + array( 'src' => $src );
		}
		return $groups;
	}

	private static function collect_local_script_handles( \WP_Scripts $wp_scripts ): array {
		// `queue` holds only what was explicitly enqueued — never the
		// dependencies WP resolves at print time. Walking it alone combined
		// `admin-bar` while silently dropping its `hoverintent-js` dep, so the
		// bundle called a function that was never in it:
		// "hoverintent is not a function", and every admin-bar hover menu died
		// for logged-in visitors. Expand deps first, then emit in dependency
		// order. (#204)
		$expanded = self::expand_with_deps( $wp_scripts );
		$per_page = self::per_page_context();

		$out = array();
		foreach ( $expanded as $handle ) {
			$info = self::combinable_script_info( $wp_scripts, $handle );
			if ( null === $info ) {
				continue;
			}
			// A builder's per-post script (Spectra `uag-js-<id>.js`) made
			// every post's bundle a file of its own: the JS side of #741.
			if ( self::is_per_page_part( (string) $info['path'], $per_page ) ) {
				continue;
			}
			$out[ $handle ] = $info;
		}

		// A script whose dependency could NOT be combined (inline data,
		// async/defer, external CDN) has to stay in the queue itself —
		// otherwise combining it drops the same dependency a second way.
		return self::drop_dependents_of_missing( $wp_scripts, $out );
	}

	/**
	 * The queue plus every registered dependency it pulls in, in dependency
	 * order (a handle always follows everything it depends on).
	 *
	 * Depth-first post-order over `WP_Scripts::$registered[$handle]->deps`.
	 * `$seen` guards a malformed cyclic registration — a cycle can't be
	 * ordered, so the handle is emitted once and the walk unwinds rather than
	 * recursing forever. (#204)
	 *
	 * @param \WP_Scripts $wp_scripts Script registry.
	 * @return string[] Handles, dependencies first.
	 */
	private static function expand_with_deps( \WP_Scripts $wp_scripts ): array {
		$ordered = array();
		$state   = array(); // handle => 1 visiting, 2 done.

		$visit = static function ( string $handle ) use ( &$visit, &$ordered, &$state, $wp_scripts ): void {
			if ( isset( $state[ $handle ] ) ) {
				return; // already emitted, or we're inside a cycle.
			}
			$state[ $handle ] = 1;
			if ( isset( $wp_scripts->registered[ $handle ] ) ) {
				foreach ( (array) $wp_scripts->registered[ $handle ]->deps as $dep ) {
					$visit( (string) $dep );
				}
			}
			$state[ $handle ] = 2;
			$ordered[]        = $handle;
		};

		foreach ( $wp_scripts->queue as $handle ) {
			$visit( (string) $handle );
		}

		return $ordered;
	}

	/**
	 * Info for a handle that can safely go in the combined bundle, or null
	 * when it must be left in the queue.
	 *
	 * @param \WP_Scripts $wp_scripts Script registry.
	 * @param string      $handle     Script handle.
	 * @return array<string,mixed>|null
	 */
	private static function combinable_script_info( \WP_Scripts $wp_scripts, string $handle ): ?array {
		if ( ! isset( $wp_scripts->registered[ $handle ] ) ) {
			return null;
		}
		$reg = $wp_scripts->registered[ $handle ];
		$src = (string) ( $reg->src ?? '' );
		if ( '' === $src ) {
			// A dependency-only alias (e.g. `jquery`) carries no file of its
			// own; nothing to concatenate, and its own deps were already
			// walked, so it isn't a blocker.
			return null;
		}
		// Skip scripts that carry inline-after data (they expect
		// to run at their original spot).
		if ( ! empty( $reg->extra['after'] ) || ! empty( $reg->extra['before'] ) || ! empty( $reg->extra['data'] ) ) {
			return null;
		}
		// A handle the user protected from defer/delay, or one Defer JS
		// auto-protects because inline code reads it, must not be absorbed
		// either. Combining moves the code into a bundle printed under a
		// DIFFERENT handle, so the exclusion the user wrote — matched by
		// handle or URL — stops matching anything and the protection is
		// silently gone. jquery-core is the case that bites: the check above
		// only catches a handle carrying its OWN inline data, while a
		// dependency of an inline consumer carries none, so it lands in the
		// bundle and the exclusion list reads as if it were still honoured.
		if ( \XSpeed\Minify_Filters::is_protected_from_bundling( $handle, $src ) ) {
			return null;
		}
		// Skip async / defer-via-strategy.
		$strategy = $reg->extra['strategy'] ?? '';
		if ( 'async' === $strategy || 'defer' === $strategy ) {
			return null;
		}
		$abs  = self::to_absolute_url( $src );
		$info = self::local_info( $abs );
		if ( null === $info ) {
			return null;
		}
		// Inside the bundle its own URL is the bundle's, and it looks for its
		// chunks in cache/xspeed/min/. (#1089)
		if ( Minifier::file_reads_own_location( $info['path'] ) ) {
			return null;
		}
		return $info + array( 'src' => $src );
	}

	/**
	 * Remove any handle whose dependency isn't in the bucket, transitively.
	 *
	 * Combining a script but not its dependency is exactly the #204 failure:
	 * the bundle runs code whose prerequisite never loaded. When a dep can't
	 * be combined — it carries inline data, is async/defer, or lives on a CDN
	 * — the safe move is to leave the dependent in the queue too, where WP
	 * prints both in the right order.
	 *
	 * A handle with no `src` (a pure alias like `jquery`) is not a blocker:
	 * it contributes no code, and its own deps were expanded separately.
	 *
	 * @param \WP_Scripts          $wp_scripts Script registry.
	 * @param array<string,mixed>  $bucket     handle => info, dependency-ordered.
	 * @return array<string,mixed> Filtered bucket, order preserved.
	 */
	private static function drop_dependents_of_missing( \WP_Scripts $wp_scripts, array $bucket ): array {
		// Iterate to a fixed point: dropping A can orphan B that depends on A.
		do {
			$dropped = false;
			foreach ( $bucket as $handle => $info ) {
				if ( ! isset( $wp_scripts->registered[ $handle ] ) ) {
					continue;
				}
				foreach ( (array) $wp_scripts->registered[ $handle ]->deps as $dep ) {
					$dep = (string) $dep;
					if ( isset( $bucket[ $dep ] ) ) {
						continue; // dep is coming along.
					}
					$dep_reg = $wp_scripts->registered[ $dep ] ?? null;
					if ( $dep_reg && '' === (string) ( $dep_reg->src ?? '' ) ) {
						continue; // alias handle, contributes no code.
					}
					unset( $bucket[ $handle ] );
					$dropped = true;
					break;
				}
			}
		} while ( $dropped );

		return $bucket;
	}

	/**
	 * What is_per_page_part() needs, read once per document.
	 *
	 * The IDs are the queried post and the global post: on an archive,
	 * builders key the file on the loop's first post, not on the term. A
	 * term or author archive's queried ID is not a post's, so it is left
	 * out: category 1 would otherwise claim every sheet numbered 1.
	 *
	 * Public because both combiners judge parts the same way: the CSS one on
	 * the finished HTML, the JS one on the enqueue queue.
	 *
	 * @return array{bases:string[],ids:int[]}
	 */
	public static function per_page_context(): array {
		$ids = array();
		if ( function_exists( 'get_queried_object' ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post ) {
				$ids[] = (int) $queried->ID;
			}
		}
		$post = $GLOBALS['post'] ?? null;
		if ( is_object( $post ) && isset( $post->ID ) ) {
			$ids[] = (int) $post->ID;
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );

		$bases = array();
		if ( ! empty( $ids ) && function_exists( 'wp_get_upload_dir' ) ) {
			$uploads = wp_get_upload_dir();
			$base    = rtrim( (string) ( $uploads['basedir'] ?? '' ), '/' );
			if ( '' !== $base ) {
				$bases[] = $base . '/';
				$real    = realpath( $base );
				if ( false !== $real && $real !== $base ) {
					$bases[] = rtrim( $real, '/' ) . '/';
				}
			}
		}

		return array(
			'bases' => $bases,
			'ids'   => $ids,
		);
	}

	/**
	 * True for a file a builder generated for the page being rendered.
	 *
	 * Builders write per-post CSS and JS under uploads and name it by post ID
	 * (Elementor `post-<id>.css`, Essential Blocks
	 * `frontend-widget-<id>.min.css`, Spectra `uag-css-<id>.css` and
	 * `uag-js-<id>.js`). The combined name includes each part's path, so a
	 * bundle holding one was a bundle of its own on every page. On The Tech
	 * Journal crawlers walking old archives wrote thousands an hour and
	 * filled the disk (#741). Left out, the file keeps its own tag, and the
	 * bundles either side are the same on every page.
	 *
	 * A number that only matches another post (a site-wide kit sheet) still
	 * combines: it is the same file everywhere. Only the number that ends the
	 * name counts, the way the builders write it: a version or a hash
	 * elsewhere in the name (`lib-4.1.1.css` on post 1) is not an ID.
	 *
	 * @param string                          $path Absolute path of the part.
	 * @param array{bases:string[],ids:int[]} $ctx  From per_page_context().
	 */
	public static function is_per_page_part( string $path, array $ctx ): bool {
		if ( '' === $path || empty( $ctx['ids'] ) || empty( $ctx['bases'] ) ) {
			return false;
		}
		// With minification on, a stylesheet's link points at min/<hash>.css,
		// which names neither uploads nor the post. Judge the sheet it was
		// built from.
		$source = Minifier::css_source( $path );
		if ( null !== $source ) {
			$path = $source;
		}
		$under_uploads = false;
		foreach ( $ctx['bases'] as $base ) {
			if ( 0 === strpos( $path, $base ) ) {
				$under_uploads = true;
				break;
			}
		}
		if ( ! $under_uploads || ! preg_match( '/[-_](\d+)(?:\.min)?\.(?:css|js)$/i', basename( $path ), $m ) ) {
			return false;
		}
		return in_array( (int) $m[1], $ctx['ids'], true );
	}

	/**
	 * Convert a possibly-relative `src` into an absolute URL.
	 *
	 * Public because Css_Combine_Buffer resolves the same URLs from parsed
	 * HTML rather than from the enqueue queue; the logic is identical and a
	 * second copy would drift. (#195)
	 */
	public static function to_absolute_url( string $src ): string {
		if ( '' === $src ) {
			return '';
		}
		if ( 0 === strpos( $src, '//' ) ) {
			return ( is_ssl() ? 'https:' : 'http:' ) . $src;
		}
		if ( 0 === strpos( $src, '/' ) ) {
			$home = home_url();
			$home = (string) preg_replace( '#/$#', '', $home );
			return $home . $src;
		}
		return $src;
	}

	/**
	 * Map a URL on this site to the file it names, whether or not the file
	 * exists yet.
	 *
	 * The plugin, theme, uploads, content and includes bases WordPress
	 * registers are checked first, and home_url() → ABSPATH only last. That
	 * fallback alone assumed wp-content sits under ABSPATH, which is false on
	 * Flywheel (/wordpress/ next to /www/wp-content), Bedrock (web/wp next to
	 * web/app) and any WP_CONTENT_DIR define. There every stylesheet mapped to
	 * a missing file, so Combine CSS combined nothing and said nothing. (#725)
	 *
	 * The URL must be on the site's host, and is then compared with each base
	 * without its scheme, as Minifier::url_to_path() does. Behind a
	 * TLS-terminating proxy, or after a move to https, the page, home_url()
	 * and content_url() don't always agree on http or https, and a
	 * subdirectory multisite's home_url() carries a path its content URLs
	 * don't. A prefix test against home_url() refused all of those.
	 *
	 * `.` and `..` segments are resolved first, as a browser would, so a href
	 * can't climb out of the base it appears to be under.
	 *
	 * @param string $url Absolute URL.
	 */
	public static function url_to_candidate_path( string $url ): ?string {
		if ( '' === $url ) {
			return null;
		}
		$clean = strtok( $url, '?#' );
		if ( ! is_string( $clean ) ) {
			return null;
		}
		$host      = wp_parse_url( $clean, PHP_URL_HOST );
		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host || ! is_string( $site_host ) || strtolower( $host ) !== strtolower( $site_host ) ) {
			return null;
		}
		$match = self::remove_dot_segments( self::strip_scheme( $clean ) );
		foreach ( self::path_bases() as $pair ) {
			list( $base_url, $base_dir ) = $pair;
			$prefix = self::strip_scheme( rtrim( (string) $base_url, '/' ) );
			if ( '' === $prefix || '' === (string) $base_dir || 0 !== strpos( $match, $prefix . '/' ) ) {
				continue;
			}
			return rtrim( (string) $base_dir, '/' ) . substr( $match, strlen( $prefix ) );
		}
		return null;
	}

	/**
	 * The reverse of url_to_candidate_path(), for rebasing `@import` and
	 * `url()` references found in a file we read from disk. A path under no
	 * known base is returned as given.
	 *
	 * @param string $path Absolute filesystem path.
	 */
	public static function path_to_url( string $path ): string {
		foreach ( self::path_bases() as $pair ) {
			list( $base_url, $base_dir ) = $pair;
			$dir = rtrim( (string) $base_dir, '/' );
			if ( '' === $dir || '' === (string) $base_url || 0 !== strpos( $path, $dir . '/' ) ) {
				continue;
			}
			// On home_url()'s scheme, as the rebased URL always was before
			// (#725). content_url() and plugins_url() follow is_ssl(), which
			// reads false behind a TLS-terminating proxy, and an http url()
			// in a combined file is blocked as mixed content on an https page.
			$scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );
			$scheme = is_string( $scheme ) && '' !== $scheme ? $scheme : 'https';
			return $scheme . ':' . self::strip_scheme( rtrim( (string) $base_url, '/' ) ) . substr( $path, strlen( $dir ) );
		}
		return $path;
	}

	/**
	 * URL base → directory pairs, most specific first. The last pair is the
	 * old home_url() → ABSPATH mapping, so an install with wp-content under
	 * ABSPATH resolves exactly as it did before.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function path_bases(): array {
		$uploads = wp_get_upload_dir();
		return array(
			array( plugins_url(), WP_PLUGIN_DIR ),
			array( get_stylesheet_directory_uri(), get_stylesheet_directory() ),
			array( get_template_directory_uri(), get_template_directory() ),
			array( (string) ( $uploads['baseurl'] ?? '' ), (string) ( $uploads['basedir'] ?? '' ) ),
			array( content_url(), WP_CONTENT_DIR ),
			array( includes_url(), ABSPATH . WPINC ),
			array( home_url(), ABSPATH ),
		);
	}

	private static function strip_scheme( string $url ): string {
		return (string) preg_replace( '#^https?://#i', '//', $url );
	}

	/**
	 * Resolve `.` and `..` in the path of a scheme-less `//host/path` URL.
	 * `..` never climbs above the host.
	 */
	private static function remove_dot_segments( string $url ): string {
		$slash = strpos( $url, '/', 2 );
		if ( false === $slash ) {
			return $url;
		}
		$out = array();
		foreach ( explode( '/', substr( $url, $slash + 1 ) ) as $seg ) {
			if ( '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				array_pop( $out );
				continue;
			}
			$out[] = $seg;
		}
		return substr( $url, 0, $slash ) . '/' . implode( '/', $out );
	}

	/**
	 * Resolve an absolute URL to a local filesystem path + mtime, or
	 * return null if the URL isn't on this site / outside web root.
	 *
	 * @return array{url:string,path:string,mtime:int}|null
	 */
	public static function local_info( string $url ): ?array {
		// Query / fragment are stripped for the filesystem lookup and kept in
		// the URL we hash against.
		$path = self::url_to_candidate_path( $url );
		// Only the asset types the combiners read. Every caller wants a
		// stylesheet or a script, and the bytes end up in a public combined
		// file, so a href that names any other file (wp-config.php, say) must
		// not be read at all.
		if ( null === $path || ! preg_match( '/\.(?:css|js|mjs)$/i', $path ) || ! file_exists( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		return array(
			'url'   => $url,
			'path'  => $path,
			'mtime' => (int) filemtime( $path ),
		);
	}

	/**
	 * Minify a concatenated CSS body in memory (issue #331).
	 *
	 * In memory on purpose: the parts have already had their `url(...)`
	 * references rewritten by rewrite_url_paths() against each source's own
	 * location, so handing the text to the file-based minifier — which
	 * rebases relative URLs against the target path — would rewrite them a
	 * second time and break every font and background image in the bundle.
	 *
	 * Fails open. A minifier exception, or output that came back empty or
	 * implausibly short, returns the original text: shipping a slightly
	 * larger stylesheet is a rounding error, shipping a truncated one
	 * unstyles the site. Same reasoning as Minifier::minify_file()'s own
	 * guard against mid-template-literal truncation.
	 */
	public static function minify_css_body( string $css ): string {
		if ( '' === trim( $css ) || ! class_exists( '\\MatthiasMullie\\Minify\\CSS' ) ) {
			return $css;
		}

		try {
			// from_text(): the body is page CSS, so nothing it names may be
			// read from disk (#1138).
			$out = (string) Css_Minifier::from_text( $css )->minify();
		} catch ( \Throwable $e ) {
			return $css;
		}

		// A minifier that returns nothing, or that claims a >95% saving on
		// already-minified inputs, has failed rather than succeeded.
		if ( '' === trim( $out ) || strlen( $out ) < ( strlen( $css ) / 20 ) ) {
			return $css;
		}

		return $out;
	}

	/**
	 * Cache key for a queue-built bundle. See combined_key().
	 *
	 * @param array<string,array<mixed>> $bucket handle => info map.
	 * @param string                     $kind   'css' or 'js'.
	 */
	private static function cache_key( array $bucket, string $kind ): string {
		$parts = array();
		foreach ( $bucket as $handle => $info ) {
			$parts[] = array(
				'id'   => (string) $handle,
				'path' => (string) ( $info['path'] ?? '' ),
				'url'  => (string) ( $info['url'] ?? '' ),
			);
		}
		return self::combined_key( $parts, $kind );
	}

	/**
	 * Name for a combined file, derived from what goes into it.
	 *
	 * md5 of the plugin version, this site's home_url(), and per part its
	 * path and content key. The old key was each part's path and mtime,
	 * which had two faults:
	 *
	 *   - It followed mtime, not bytes, so an in-place edit that kept the
	 *     mtime (or an edit to an @import child) served stale CSS, and a
	 *     touch with no change orphaned every cached page.
	 *   - It left out the site. The combined body rewrites every url() to an
	 *     ABSOLUTE URL built from home_url(), and min/combined/ is shared by
	 *     every blog on a network, so the first subsite to render a set of
	 *     sheets wrote its own origin into the file every other subsite then
	 *     served. home_url() is taken whole, path included, because a
	 *     subdirectory subsite's URLs carry its path.
	 *
	 * A part that is already one of our minified files is named by content,
	 * so its basename is its content key and costs no IO. Any other part gets
	 * its key from Asset_Manifest, which also follows the @import children
	 * the combiner inlines.
	 *
	 * @param array<int,array{id?:string,path:string,url?:string}> $parts In output order.
	 * @param string                                               $kind  'css' or 'js'.
	 */
	public static function combined_key( array $parts, string $kind ): string {
		$signature = array(
			defined( 'XSPEED_VERSION' ) ? (string) XSPEED_VERSION : '',
			Asset_Manifest::SCHEMA,
			rtrim( (string) home_url(), '/' ),
			$kind,
		);
		foreach ( $parts as $part ) {
			$path        = (string) ( $part['path'] ?? '' );
			$signature[] = array(
				(string) ( $part['id'] ?? '' ),
				$path,
				self::part_content_key( $path, (string) ( $part['url'] ?? '' ), $kind ),
			);
		}
		return md5( (string) wp_json_encode( $signature ) );
	}

	/**
	 * Content key for one part of a combined file.
	 *
	 * @param string $path Absolute path of the part.
	 * @param string $url  URL the combiner resolves the part's imports against.
	 * @param string $kind 'css' or 'js'.
	 */
	private static function part_content_key( string $path, string $url, string $kind ): string {
		if ( '' === $path ) {
			return '';
		}
		// Our own minified output, min/<content key>.<ext>: the name is the key.
		$min_root = rtrim( Minifier::min_dir(), '/' ) . '/';
		if ( 0 === strpos( $path, $min_root ) && false === strpos( substr( $path, strlen( $min_root ) ), '/' ) ) {
			return basename( $path );
		}
		$key = Asset_Manifest::key_for(
			'part-' . $kind,
			$path,
			static function () use ( $kind, $url ): array {
				return 'css' === $kind && '' !== $url ? Asset_Manifest::import_dependencies( $url ) : array();
			}
		);
		return null === $key ? 'unreadable' : $key;
	}

	private static function read_local_file( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP_Filesystem unavailable on frontend; we already validated existence + readability.
		$body = file_get_contents( $path );
		return is_string( $body ) ? $body : '';
	}

	/**
	 * A file's bytes, or null when it could not be read.
	 *
	 * read_local_file() answers '' for both a failed read and an empty file,
	 * and replacing a bundle pages already link has to tell them apart.
	 */
	private static function read_or_null( string $path ): ?string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP_Filesystem unavailable on frontend.
		$body = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the null return is the report.
		return is_string( $body ) ? $body : null;
	}

	/**
	 * Recursively inline `@import url(...)` (and `@import "...";`)
	 * statements. Cycles detected via depth limit; cross-origin imports
	 * are left alone.
	 */
	public static function resolve_imports( string $css, string $base_url, int $depth ): string {
		if ( $depth > self::MAX_IMPORT_DEPTH ) {
			return $css;
		}
		return (string) preg_replace_callback(
			'#@import\s+(?:url\s*\(\s*)?["\']?([^"\')]+)["\']?\s*\)?\s*([^;]*);#i',
			static function ( $m ) use ( $base_url, $depth ) {
				$target = trim( (string) $m[1] );
				$media  = trim( (string) $m[2] );
				$abs    = self::resolve_relative( $target, $base_url );
				$info   = self::local_info( $abs );
				if ( null === $info ) {
					return $m[0]; // external or unresolvable; leave as-is.
				}
				$body = self::read_local_file( $info['path'] );
				if ( '' === $body ) {
					return $m[0];
				}
				$body = self::rewrite_url_paths( $body, $info['url'] );
				$body = self::resolve_imports( $body, $info['url'], $depth + 1 );
				if ( '' !== $media ) {
					return '@media ' . $media . " {\n" . $body . "\n}\n";
				}
				return $body;
			},
			$css
		);
	}

	/**
	 * Rewrite every `url(...)` whose argument is a relative path so it
	 * becomes absolute (resolved against the source file's URL). The
	 * combined file lives at a different location, so relative paths
	 * would otherwise break.
	 *
	 * Skips: absolute URLs (http://, https://, //), data: URIs,
	 * `#fragment-only`, blob:, javascript: (which shouldn't appear in
	 * CSS but won't crash).
	 */
	public static function rewrite_url_paths( string $css, string $base_url ): string {
		return (string) preg_replace_callback(
			'#url\(\s*(["\']?)([^"\')]+)\1\s*\)#i',
			static function ( $m ) use ( $base_url ) {
				$quote = $m[1];
				$raw   = trim( (string) $m[2] );
				if ( '' === $raw ) {
					return $m[0];
				}
				if (
					0 === strpos( $raw, 'data:' )
					|| 0 === strpos( $raw, 'blob:' )
					|| 0 === strpos( $raw, '#' )
					|| 0 === strpos( $raw, 'http://' )
					|| 0 === strpos( $raw, 'https://' )
					|| 0 === strpos( $raw, '//' )
				) {
					return $m[0];
				}
				$abs = self::resolve_relative( $raw, $base_url );
				return 'url(' . $quote . $abs . $quote . ')';
			},
			$css
		);
	}

	/**
	 * Resolve a relative URL (no scheme, no leading /) against a base
	 * URL. Public so tests can exercise it directly.
	 */
	public static function resolve_relative( string $target, string $base_url ): string {
		// Order matters — '//' is a prefix of '/' so the protocol-relative
		// check must happen BEFORE the leading-slash anchor.
		if ( 0 === strpos( $target, '//' ) ) {
			return ( is_ssl() ? 'https:' : 'http:' ) . $target;
		}
		if ( 0 === strpos( $target, '/' ) ) {
			$parts = wp_parse_url( $base_url );
			if ( ! is_array( $parts ) ) {
				return $target;
			}
			$origin = ( $parts['scheme'] ?? 'http' ) . '://' . ( $parts['host'] ?? '' );
			if ( isset( $parts['port'] ) ) {
				$origin .= ':' . $parts['port'];
			}
			return $origin . $target;
		}
		if ( 0 === strpos( $target, 'http://' ) || 0 === strpos( $target, 'https://' ) ) {
			return $target;
		}
		// Relative. Strip filename from base, resolve.
		$base_path = (string) wp_parse_url( $base_url, PHP_URL_PATH );
		$base_dir  = rtrim( str_replace( basename( $base_path ), '', $base_path ), '/' );
		$parts     = wp_parse_url( $base_url );
		$origin    = ( $parts['scheme'] ?? 'http' ) . '://' . ( $parts['host'] ?? '' );
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . $parts['port'];
		}
		// Collapse ../
		$joined  = $base_dir . '/' . $target;
		$segments = array();
		foreach ( explode( '/', $joined ) as $seg ) {
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				array_pop( $segments );
				continue;
			}
			$segments[] = $seg;
		}
		return $origin . '/' . implode( '/', $segments );
	}

	private static function ensure_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$silence = $dir . '/index.php';
		if ( ! file_exists( $silence ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents -- bootstrap-time helper, WP_Filesystem unavailable.
			file_put_contents( $silence, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Record that a combined file is STILL IN USE, by refreshing its mtime.
	 *
	 * The combiner only writes a file when it does not already exist, so a
	 * stylesheet in continuous use kept its original mtime forever. Cache GC
	 * collects `min/` on a 30-day max-age measured from mtime, so it read a
	 * file served on every page load as "untouched for a month" and deleted
	 * it — leaving every cached page pointing at a 404. (#190)
	 *
	 * This is the cheap half of the fix: it keeps a live asset LOOKING young,
	 * which is what the age heuristic needed all along. The real guarantee is
	 * `Cache_GC`'s reachability check — an asset a cached page references is
	 * never collected whatever its age — because mtime cannot help an asset
	 * whose page is a static HIT that never runs PHP.
	 *
	 * Rate-limited to once a day per file on render. HTML retirement forces a
	 * refresh so an overdue static page can give its edge copy a fresh grace. A
	 * touch() per request would be pointless filesystem traffic when the
	 * threshold is measured in days.
	 */
	public static function mark_in_use( string $file, bool $force = false ): bool {
		return self::with_asset_lock( $file, static function () use ( $file, $force ): bool {
		$now  = time();
		clearstatcache( true, $file );
		$mtime = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a racing purge can unlink between the exists check and here; false is handled.
		if ( false === $mtime ) {
			return false;
		}
		if ( ! $force && ( $now - $mtime ) < DAY_IN_SECONDS ) {
			return true;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- refreshing our own cache file's mtime; WP_Filesystem has no touch() and is unavailable on the frontend.
		if ( @touch( $file, $now ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort liveness hint; a failure is not worth an error on a page render.
			return true;
		}
		// Setting a given time needs the file's owner; "now" needs only write
		// access. A file another user created (a deploy, WP-CLI as root)
		// refused the first and stopped every purge that linked it (R14).
		clearstatcache( true, $file );
		if ( @touch( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
			return true;
		}
		// Not writable by PHP: a copy put in its place is ours and new.
		$copy = $file . '.' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.tmp';
		if ( @copy( $file, $copy ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure falls through to the refusal.
			if ( @rename( $copy, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- atomic replace inside our own cache folder.
				return true;
			}
			wp_delete_file( $copy );
		}
		return false;
		} );
	}

	/** A replacement publication participates in the collector's existing-file lock. */
	public static function publish_asset( string $file, string $contents, ?string $generation = null ): bool {
		return self::with_asset_lock( $file, static function () use ( $file, $contents, $generation ): bool {
			if ( null !== $generation && $generation !== Minifier::purge_stamp() ) { return false; }
			// A receipt belongs to the bytes published with it, including an empty generation.
			$receipt = $file . '.generation';
			if ( is_file( $receipt ) ) { wp_delete_file( $receipt ); clearstatcache( true, $receipt ); if ( file_exists( $receipt ) ) { return false; } }
			if ( ! Asset_Manifest::write_atomic( $file, $contents ) ) { return false; }
			return null === $generation || Minifier::record_rebuild( $file, $generation );
		} );
	}

	private static array $asset_lock_paths = array();

	/** @var float Seconds one lock may wait inside patiently(); 0 gives up at once. */
	private static float $patience = 0.0;

	/** @var float Seconds of waiting this request has left, across every purge. */
	private static float $patience_left = 15.0;

	/**
	 * Lock files whose holder outlasted a wait in this request.
	 *
	 * A holder that kept a lock for a whole wait is stuck (a frozen worker,
	 * a stalled disk), not finishing. Every page linking the same file
	 * waited for it again, so one stuck lock held a post save for the whole
	 * 15 s budget while a visitor's request queued behind it (#1128).
	 *
	 * @var array<string,true>
	 */
	private static array $stuck = array();

	/**
	 * Lower the waiting this request may still do.
	 *
	 * A save purges as a side effect, and the person saving is waiting for
	 * the editor, so it gives up sooner than a purge somebody asked for.
	 *
	 * @param float $seconds Most seconds left to wait, across every lock.
	 */
	public static function cap_patience( float $seconds ): void {
		self::$patience_left = min( self::$patience_left, max( 0.0, $seconds ) );
	}

	/** Test seam: a fresh request's waiting budget. */
	public static function reset_patience(): void {
		self::$patience_left = 15.0;
		self::$patience      = 0.0;
		self::$stuck         = array();
	}

	/**
	 * Run $action with locks that wait a little for their holder.
	 *
	 * A purge used to give up on any page whose lock a visitor held for a
	 * moment, and on any linked file a visitor was refreshing, so a purge on
	 * a busy site left old pages served as HIT. Only purges wait: visitors
	 * and the collector still never wait, so two waiters can only be two
	 * purges, and their bounded waits end. The request-wide budget keeps a
	 * purge from holding its request for long when something keeps a lock.
	 *
	 * @param callable $action   The work.
	 * @param float    $per_lock Seconds one lock may wait.
	 * @return mixed What $action returns.
	 */
	public static function patiently( callable $action, float $per_lock = 1.0 ) {
		$outer          = self::$patience;
		self::$patience = max( $outer, $per_lock );
		try {
			return $action();
		} finally {
			self::$patience = $outer;
		}
	}

	/**
	 * Take the lock, waiting up to the current patience for its holder.
	 *
	 * @param resource $handle Open lock file.
	 * @param string   $path   The lock file, to remember a stuck holder by.
	 */
	private static function acquire( $handle, string $path = '' ): bool {
		if ( flock( $handle, LOCK_EX | LOCK_NB ) ) {
			unset( self::$stuck[ $path ] );
			return true;
		}
		$wait = isset( self::$stuck[ $path ] ) ? 0.0 : min( self::$patience, self::$patience_left );
		if ( $wait <= 0.0 ) {
			return false;
		}
		$start = microtime( true );
		$until = $start + $wait;
		$got   = false;
		do {
			usleep( 5000 );
			$got = flock( $handle, LOCK_EX | LOCK_NB );
		} while ( ! $got && microtime( true ) < $until );
		self::$patience_left = max( 0.0, self::$patience_left - ( microtime( true ) - $start ) );
		if ( ! $got && '' !== $path ) {
			self::$stuck[ $path ] = true;
		}
		return $got;
	}

	/** Serialize asset retirement with collection; failure keeps its cached HTML. */
	public static function with_asset_lock( string $file, callable $action ): bool {
		$dir = XSPEED_CACHE_DIR;
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) { return false; }
		$parent = realpath( dirname( $file ) );
		$identity = ( false === $parent ? dirname( $file ) : $parent ) . '/' . basename( $file );
		$stripe = substr( hash( 'sha256', $identity ), 0, 2 );
		if ( isset( self::$asset_lock_paths[ $stripe ] ) ) {
			if ( isset( self::$asset_lock_paths[ $stripe ][ $identity ] ) ) { return false; }
			self::$asset_lock_paths[ $stripe ][ $identity ] = true;
			try { return (bool) $action(); } finally { unset( self::$asset_lock_paths[ $stripe ][ $identity ] ); }
		}
		$path = $dir . '/.xspeed-asset-lock-' . $stripe . '.lock';
		// flock does not write the file. A readable CLI-owned stripe remains usable by PHP.
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- flock needs a local handle; failure refuses the operation.
		if ( false === $handle && function_exists( 'umask' ) ) {
			// Empty coordination files must remain readable when a privileged CLI uses umask 077.
			$mask = umask( 0133 );
			try { $handle = @fopen( $path, 'c+b' ); } finally { umask( $mask ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- flock needs a local handle; failure refuses the operation.
		} elseif ( false === $handle ) {
			$handle = @fopen( $path, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- flock needs a local handle; failure refuses the operation.
			if ( false !== $handle && function_exists( 'chmod' ) ) { @chmod( $path, 0644 ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged -- keeps the empty lock file readable to PHP.
		}
		if ( false === $handle ) {
			$handle = self::open_spare_lock( $path );
		}
		if ( false === $handle ) { return false; }
		try {
			if ( ! self::acquire( $handle, $path ) ) { return false; }
			self::$asset_lock_paths[ $stripe ] = array( $identity => true );
			return (bool) $action();
		} finally {
			unset( self::$asset_lock_paths[ $stripe ] );
			flock( $handle, LOCK_UN );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- releases our asset lock handle.
		}
	}

	/** Whether this request already logged an unopenable lock file. */
	private static bool $spare_logged = false;

	/**
	 * Open a stand-in for a lock file PHP cannot open.
	 *
	 * A lock file left owned by another user with no read permission (a
	 * deploy user, a restored backup) refused every purge that touched its
	 * stripe, and since nearly every page links the same few files, that was
	 * every page: Purge All left all of them served (#1128). The web server's
	 * PHP processes all fail on the same file, so they all agree on the
	 * stand-in and still exclude each other; only a process that can open the
	 * original (root's WP-CLI) locks something else, and the collector's
	 * age check still covers that rare overlap.
	 *
	 * @param string $path The lock file that could not be opened.
	 * @return resource|false
	 */
	private static function open_spare_lock( string $path ) {
		$spare  = substr( $path, 0, -5 ) . '.spare.lock';
		$handle = @fopen( $spare, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- flock needs a local handle; failure refuses the operation.
		// Once an hour: every purge would otherwise add the same row.
		if ( ! self::$spare_logged && class_exists( Activity_Log::class ) && false === get_transient( 'xspeed_spare_lock_logged' ) ) {
			self::$spare_logged = true;
			set_transient( 'xspeed_spare_lock_logged', 1, HOUR_IN_SECONDS );
			Activity_Log::record(
				'cache_lock_unreadable',
				sprintf(
					/* translators: %s: path of the lock file, relative to the WordPress folder. */
					__( 'xSpeed cannot open its lock file %s (wrong owner or permissions), so it used a spare lock beside it. Delete the file or give it back to the web server user.', 'xspeed' ),
					self::site_relative_path( $path )
				),
				Activity_Log::WARN
			);
		}
		return $handle;
	}

	/**
	 * A path the admin can find: relative to the WordPress folder when it is
	 * inside it. The bare file name alone did not say which folder to open.
	 */
	private static function site_relative_path( string $path ): string {
		$root = defined( 'ABSPATH' ) ? rtrim( str_replace( '\\', '/', (string) ABSPATH ), '/' ) . '/' : '';
		$norm = str_replace( '\\', '/', $path );
		return '' !== $root && 0 === strpos( $norm, $root ) ? substr( $norm, strlen( $root ) ) : $norm;
	}
}
