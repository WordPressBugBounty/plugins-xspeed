<?php
/**
 * Resource Hints processor — pure HTML transformer for resource hints.
 *
 * Given a fully-rendered page and the Preload module's options, it:
 *   1. Ranks every eligible <img> by the largest declared size it can read —
 *      width×height attributes, else the widest srcset candidate — boosted by
 *      the author's own priority signals (fetchpriority="high", an explicit
 *      loading="eager") and lightly weighted by document position, and emits
 *      a <link rel="preload" as="image" fetchpriority="high"> for the top N
 *      in the <head>, carrying srcset/sizes as imagesrcset/imagesizes so the
 *      browser can pick the right candidate — then adds fetchpriority="high"
 *      to the <img> itself. Ranking by size rather than document position:
 *      the first images on a real page are usually header chrome, not the
 *      hero (#96). Images inside <footer>/<nav>/<aside>, images the theme
 *      explicitly lazy-loads, and tiny images do not compete by default
 *      (FBS-84576). An opt-in admits early sized lazy images. (#593)
 *   2. Emits <link rel="preconnect"> for detected web-font hosts
 *      (fonts.googleapis.com + fonts.gstatic.com) and any user-supplied
 *      hosts, deduped.
 *
 * Kept as a pure static so the test suite can drive it without booting the
 * module or WordPress hooks (mirrors Lazy_Loader::process_html). All output
 * is escaped at build time; callers echo the result verbatim into the body.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Resource_Hints_Processor {

	/**
	 * Set while this Free understands `require_img_match` on a supplied
	 * candidate, so an add-on can ask for it only from a Free that checks it.
	 */
	public const MATCH_SUPPLIED_IMAGE = true;

	/**
	 * Set while this Free checks `require_img_match` on each item of a
	 * supplied list on its own: each marked `img` item preloads only when
	 * one current <img> still fetches it, and a failed item is dropped
	 * without taking the others with it.
	 */
	public const MATCH_EACH_SUPPLIED_IMAGE = true;

	/** @var array<string,mixed>|null CDN options for this transform, never inferred from a hostname. */
	private static $cdn_context = null;

	/**
	 * The Lazy module's image exclusions while it lazy-loads images, else
	 * null. Only then may this make an <img> lazy again. (#822)
	 *
	 * @var string[]|null
	 */
	private static $lazy_rules = null;

	/**
	 * Read and edit tags as the browser parses them: attributes by their
	 * boundaries, script escapes, and template and noscript bodies. On while
	 * measured loading is on, so a page without it reads as before. (#822)
	 *
	 * @var bool
	 */
	private static $bounded = false;

	/** Experimental admission limit; it counts images, not rendered viewport positions. */
	private const LAZY_RANK_WINDOW = 5;

	/**
	 * Transform the page HTML, injecting preload + preconnect hints.
	 *
	 * @param string               $html Fully-rendered page HTML.
	 * @param array<string,mixed>  $opts Preload module settings.
	 * @return string Rewritten HTML (unchanged when disabled or no match).
	 */
	public static function process( string $html, array $opts ): string {
		$previous = self::$cdn_context;
		$bounded  = self::$bounded;
		$lazy     = self::$lazy_rules;
		self::$cdn_context = isset( $opts['cdn_context'] ) && is_array( $opts['cdn_context'] ) ? $opts['cdn_context'] : null;
		self::$bounded     = ! empty( $opts['lcp_measured_loading'] );
		self::$lazy_rules  = empty( $opts['lazy_images'] ) ? null : array_values( array_filter( array_map( 'strval', (array) ( $opts['eager_excluded_images'] ?? array() ) ) ) );
		try {
			return self::transform( $html, $opts );
		} finally {
			self::$cdn_context = $previous;
			self::$bounded     = $bounded;
			self::$lazy_rules  = $lazy;
		}
	}

	/** @param array<string,mixed> $opts Module settings and request context. */
	private static function transform( string $html, array $opts ): string {
		if ( empty( $opts['enabled'] ) ) {
			return $html;
		}

		// Only touch real HTML documents. A JSON/XML/feed body that happens
		// to reach here should pass through untouched.
		if ( false === stripos( $html, '<html' ) && false === stripos( $html, '<body' ) && false === stripos( $html, '<head' ) ) {
			return $html;
		}

		$hints    = '';
		$measured = ! empty( $opts['lcp_measured_loading'] );
		$matched  = false;
		$decided  = false;

		if ( ! empty( $opts['preconnect'] ) || ! empty( $opts['preconnect_hosts'] ) ) {
			$hints .= self::build_preconnect( $html, (array) ( $opts['preconnect_hosts'] ?? array() ), ! empty( $opts['preconnect'] ) );
		}

		// A main image chosen for this page, or by a site-wide rule, replaces
		// the automatic pick (#703). Null when nothing was chosen, or when the
		// chosen image is not on the page: the automatic pick then runs as
		// before. An empty list means "None": no image preload, no `high`.
		$chosen = ! empty( $opts['lcp_preload'] ) && isset( $opts['lcp_choice'] )
			? self::chosen_candidates( $html, $opts['lcp_choice'], $measured )
			: null;

		if ( null !== $chosen ) {
			[ $html, $preload ] = self::build_chosen_preload( $html, $chosen, $measured );
			$hints .= $preload;
		} elseif ( ! empty( $opts['lcp_preload'] ) ) {
			$count      = max( 0, (int) ( $opts['lcp_image_count'] ?? 1 ) );
			$exclusions = array_filter( array_map( 'strval', (array) ( $opts['lcp_exclusions'] ?? array() ) ) );
			$page_url   = (string) ( $opts['page_url'] ?? '' );
			// The measured main image is asked for only here: a chosen image,
			// None, or preloading off each leave the page as it is. (#822)
			$device       = (string) ( $opts['device'] ?? '' );
			$measured_url = $measured && $count > 0 ? self::measured_lcp_url( $page_url, $device ) : '';
			$result       = self::build_lcp_preload( $html, $count, $exclusions, $page_url, ! empty( $opts['lcp_rank_by_size'] ), $measured_url, $device );
			[ $html, $preload ] = $result;
			$matched = $result[2] ?? false;
			$decided = $result[3] ?? false;
			$hints  .= $preload;
		}

		// The manual list runs AFTER the automatic pick so it can deduplicate
		// against it: a URL both name should carry ONE hint, not two. It exists
		// for the image the detector cannot see — most often a hero section's
		// CSS background-image, where the LCP element is a <div> with none of
		// the width/height/fetchpriority signals the scorer reads. On the site
		// that surfaced this, 3.3s of a 5.3s mobile LCP was pure discovery
		// delay for exactly such an image. (FBS-84578)
		$manual = array_filter( array_map( 'strval', (array) ( $opts['preload_images'] ?? array() ) ) );
		// A page set to None (#703) gets no image preload from the list either.
		if ( ! empty( $manual ) && array() !== $chosen ) {
			$hints .= self::build_manual_image_preloads( $manual, $hints );
		}

		// Full-page eager promotion for Lazy-excluded heroes (FBS-83553 H2). The
		// Lazy module only filters the_content/thumbnail/avatar/widget, so a
		// theme/builder hero printed OUTSIDE those keeps WP core's
		// loading="lazy". This pass runs over the whole document, so it can reach
		// those heroes: for any <img> matching an exclusion pattern, strip lazy +
		// set fetchpriority=high. NOTE: this mutates $html even when no <head>
		// hints are emitted, so it must apply before the empty-$hints early-out.
		// After a check against the current <img> (#822), the page's `high`
		// is already decided: the matched image holds it, or a stale answer
		// means nothing gets it. With measured loading on, only that one
		// image may change, so the pass is skipped altogether.
		$eager = array_filter( array_map( 'strval', (array) ( $opts['eager_excluded_images'] ?? array() ) ) );
		if ( ! empty( $eager ) && ! ( $decided && $measured ) ) {
			$html = self::promote_excluded_images( $html, $eager, null === $chosen && ! $decided, $measured );
		}

		if ( '' === $hints ) {
			return $html;
		}

		return self::inject_into_head( $html, $hints, $matched );
	}

	/**
	 * How many entries of the manual preload list are honoured. Preloading
	 * competes with the page for its top network priority — a long list
	 * inverts the benefit, so the cap is deliberately small.
	 */
	private const MAX_MANUAL_PRELOADS = 3;

	/**
	 * One `<link rel="preload" as="image">` per manual list entry.
	 *
	 * Entries are full URLs or site-relative paths. Anything that is neither
	 * (a data: URI, a bare word) is skipped rather than guessed at, and a URL
	 * the automatic pick already emitted is skipped too — one hint per image,
	 * whoever names it first.
	 *
	 * @param array<int,string> $urls           The configured list.
	 * @param string            $existing_hints Hints already built this request.
	 */
	private static function build_manual_image_preloads( array $urls, string $existing_hints ): string {
		/**
		 * Filter the manual image-preload list before it is emitted.
		 *
		 * @param array<int,string> $urls Configured URLs, in panel order.
		 */
		$urls = (array) apply_filters( 'xspeed_preload_images', $urls );

		$out  = '';
		$seen = array();
		foreach ( $urls as $url ) {
			$url = trim( (string) $url );
			if ( '' === $url ) {
				continue;
			}
			// A full URL or a site-relative path; nothing else is guessable.
			$is_absolute = (bool) preg_match( '#^https?://#i', $url );
			$is_relative = '' !== $url && '/' === $url[0] && ( strlen( $url ) < 2 || '/' !== $url[1] );
			if ( ! $is_absolute && ! $is_relative ) {
				continue;
			}
			$href = esc_url( $url );
			if ( '' === $href || isset( $seen[ $href ] ) || false !== strpos( $existing_hints, 'href="' . $href . '"' ) ) {
				continue;
			}
			$seen[ $href ] = true;
			$out          .= '<link rel="preload" as="image" href="' . $href . '" fetchpriority="high">';
			if ( count( $seen ) >= self::MAX_MANUAL_PRELOADS ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Strip core `loading="lazy"` and add `decoding="async"` on every <img>
	 * whose tag matches one of the given exclusion substrings. Mirrors what
	 * Lazy_Loader does for an excluded image inside the_content, but page-wide
	 * so heroes outside it are covered too. (FBS-83553 H2)
	 *
	 * Only the first visible match outside <footer>/<nav>/<aside> gets
	 * `fetchpriority="high"`, and only when no image in the page holds it yet.
	 * Every match used to get it, so a pattern naming the header and footer
	 * logo, or a hero in a closed accordion, put several images at High. (#558)
	 *
	 * @param string   $html       Full page HTML.
	 * @param string[] $exclusions Substring patterns identifying above-the-fold heroes.
	 * @param bool     $real       Count only real tags, as the measured pass does.
	 */
	private static function promote_excluded_images( string $html, array $exclusions, bool $grant_high = true, bool $real = false ): string {
		$img_re  = '#<img\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>#i';
		$high_re = '#<img\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*?(?<![-\w])fetchpriority\s*=\s*["\']?high\b#i';
		// A chosen main image (#703) owns the page's `high`, even when it is a
		// background with no <img> to carry it, and "None" means none at all.
		// With measured loading on, a template's `high` is not the page's: it
		// kept the real hero from getting one. (#822)
		$images  = $real ? self::real_tags( $html, array( 'img' ) ) : null;
		$claimed = ! $grant_high;
		if ( ! $claimed && null !== $images ) {
			foreach ( $images as $image ) {
				$claimed = $claimed || 'high' === strtolower( self::attr( $image[0], 'fetchpriority' ) );
			}
		} elseif ( ! $claimed ) {
			$claimed = (bool) preg_match( $high_re, $html );
		}
		$skip    = $claimed ? array() : array_merge( self::chrome_container_ranges( $html ), Lazy_Loader::hidden_ranges( $html ) );

		$promote = static function ( array $m ) use ( $exclusions, &$claimed, $skip ) {
			[ $tag, $offset ] = $m;
			foreach ( $exclusions as $needle ) {
				if ( '' !== $needle && false !== stripos( $tag, $needle ) ) {
					$tag = self::$bounded ? self::remove_attribute( $tag, 'loading', 'lazy', -1 ) : (string) preg_replace( '#\s*\bloading=(["\'])\s*lazy\s*\1#i', '', $tag );
					if ( ! $claimed && ! self::offset_in_ranges( (int) $offset, $skip ) && ! self::tag_hidden( $tag, 'img' ) ) {
						$tag     = self::set_fetchpriority( $tag );
						$claimed = true;
					}
					if ( self::$bounded ? null === self::attribute( $tag, 'decoding' ) : ! preg_match( '#\bdecoding=#i', $tag ) ) {
						$tag = (string) preg_replace( '#<img\b#i', '<img decoding="async"', $tag, 1 );
					}
					return $tag;
				}
			}
			return $tag;
		};
		if ( null !== $images ) {
			return self::rewrite_tags( $html, $images, $promote );
		}

		$result = preg_replace_callback(
			$img_re,
			static function ( array $m ) use ( $promote ) {
				return $promote( $m[0] );
			},
			$html,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);

		return is_string( $result ) ? $result : $html;
	}

	/**
	 * Build preconnect <link>s for detected font hosts + user hosts.
	 * Deduped and idempotent (skips hosts already preconnected in $html).
	 *
	 * @param string   $html      Page HTML (scanned for font stylesheets).
	 * @param string[] $user_hosts Extra hosts to always preconnect.
	 * @param bool     $auto_fonts Whether to auto-add font hosts.
	 * @return string preconnect <link> markup.
	 */
	private static function build_preconnect( string $html, array $user_hosts, bool $auto_fonts ): string {
		$hosts = array();

		if ( $auto_fonts && false !== stripos( $html, 'fonts.googleapis.com' ) ) {
			// The stylesheet is on googleapis; the font files stream from
			// gstatic — preconnect both, gstatic needs crossorigin.
			$hosts['https://fonts.googleapis.com'] = false;
			$hosts['https://fonts.gstatic.com']    = true;
		}

		foreach ( $user_hosts as $host ) {
			$host = trim( (string) $host );
			if ( '' === $host ) {
				continue;
			}
			// Cross-origin hosts get crossorigin by default; harmless for
			// same-scheme document hosts and required for fonts/fetch.
			$hosts[ untrailingslashit( $host ) ] = true;
		}

		$out = '';
		foreach ( $hosts as $host => $crossorigin ) {
			// Idempotency: skip a host already preconnected in the document.
			// Both patterns need the word: most pages lack it, and the scans
			// for it cost more than the rest of this pass. (#1028)
			if ( false !== stripos( $html, 'preconnect' ) && preg_match( '#rel=["\']preconnect["\'][^>]*' . preg_quote( $host, '#' ) . '#i', $html )
				|| preg_match( '#' . preg_quote( $host, '#' ) . '[^>]*rel=["\']preconnect["\']#i', $html ) ) {
				continue;
			}
			$out .= sprintf(
				'<link rel="preconnect" href="%s"%s>' . "\n",
				esc_url( $host ),
				$crossorigin ? ' crossorigin' : ''
			);
		}

		return $out;
	}

	/**
	 * Find the first $count eligible <img> tags, add fetchpriority="high"
	 * to each, and return the matching <link rel=preload as=image> markup.
	 *
	 * @param string   $html       Page HTML.
	 * @param int      $count      How many top images to preload.
	 * @param string[] $exclusions Substring patterns that exempt an <img>.
	 * @param string   $page_url   The page being served, for the candidate seam.
	 * @param bool     $by_size    Admit early sized lazy images and omit their priority boosts.
	 * @param string   $measured_url The measured main image of this page copy, or ''.
	 * @param string   $device     The cache copy the measurement is for, '' for one copy for every device.
	 * @return array{0:string,1:string,2?:bool,3?:bool} [rewritten html, preload markup, true when one current <img> was matched, true when a check against the current <img> decided the page]
	 */
	private static function build_lcp_preload( string $html, int $count, array $exclusions, string $page_url = '', bool $by_size = false, string $measured_url = '', string $device = '' ): array {
		if ( $count < 1 ) {
			return array( $html, '' );
		}

		/**
		 * Supply the LCP preload candidate for this page instead of the
		 * automatic pick.
		 *
		 * The automatic pick reads the served HTML, so it cannot see a hero set
		 * as a background in an external stylesheet, and it skips an <img> that
		 * WordPress core marked lazy. An extension that has measured the page in
		 * a browser can answer instead. Return null to leave the automatic pick
		 * in charge; return an array to replace it:
		 *
		 *  - `url`    (string) the image to preload; an empty string means the
		 *             page has no LCP image, so nothing is preloaded;
		 *  - `srcset` (string, optional) and `sizes` (string, optional), emitted
		 *             as `imagesrcset` / `imagesizes`;
		 *  - `kind`   (string, optional) `img` or `background`, passed to the URL
		 *             filters below. An image no <img> on the page carries is a
		 *             background regardless;
		 *  - `media`  (string, optional) a media query for the preload link.
		 *
		 * Or a list of up to three such arrays, each with its own `media`, when
		 * phones and desktops paint different images: each device then preloads
		 * its own. Any `media` (also on a single answer) sets the matched <img>s
		 * to `loading="lazy"`, so a device never downloads the other one's hero.
		 *
		 * Anything else (an empty list, a URL that is not a string, a URL
		 * esc_url() refuses, a relative URL such as `hero.png`, a `media` that
		 * is not a string, over 200 characters or holding `<`, `>` or `"`) is
		 * not understood, and the automatic pick runs.
		 *
		 * The `<img>` carrying that URL, if the page has one, gets
		 * `fetchpriority="high"` and loses `loading="lazy"`. The URL filters
		 * below (`xspeed_lcp_preload_url` and friends) still apply.
		 *
		 * A single `img` answer may also set `require_img_match` (bool) when
		 * Resource_Hints_Processor::MATCH_SUPPLIED_IMAGE is defined. The
		 * preload is then built from the one current <img> that fetches the
		 * URL, with that tag's own src, srcset and sizes. With no such <img>,
		 * or more than one, nothing is preloaded or promoted: the measurement
		 * is older than the page.
		 *
		 * When Resource_Hints_Processor::MATCH_EACH_SUPPLIED_IMAGE is
		 * defined, each `img` item of a list may set it too. Each marked item
		 * is checked on its own in the same way and keeps its `media`; one
		 * that fails is dropped, never preloaded as a background. Items that
		 * are not marked are dropped too, except backgrounds, which preload
		 * as before. A marked <img> scoped by `media` gets
		 * `fetchpriority="high"` and is made lazy where the Lazy module
		 * allows it, so the device that hides it does not download it.
		 *
		 * @param array|null $candidate Null = no opinion.
		 * @param string     $page_url  The page being served; empty outside a request.
		 */
		$supplied = self::supplied_candidates( apply_filters( 'xspeed_lcp_preload_candidate', null, $page_url ) );

		// An answer that asks for a check against the current <img> is
		// checked as given: each marked item against the current <img>
		// that fetches its own URL (MATCH_EACH_SUPPLIED_IMAGE). A measurement
		// that names another size of the same image never stands in for a
		// stale URL. Backgrounds keep their own path; an <img> item that is
		// not marked cannot be checked, so it gets nothing.
		if ( null !== $supplied && in_array( true, array_column( $supplied, 'require_img_match' ), true ) ) {
			$marked      = array();
			$backgrounds = array();
			foreach ( $supplied as $at => $candidate ) {
				if ( 'background' === $candidate['kind'] ) {
					$backgrounds[] = $candidate;
				} elseif ( $candidate['require_img_match'] ) {
					$marked[ $at ] = $candidate;
				}
			}
			$preload = '';
			if ( ! empty( $backgrounds ) ) {
				[ $html, $preload ] = self::build_supplied_preload( $html, $backgrounds, self::$bounded );
			}
			// The measurement picks which marked item is this copy's main
			// image: that item loads straight away, keeping its `media`, and
			// the other scoped heroes are made lazy again where the Lazy
			// module allows it. When the picked item fails its own check in
			// a device copy, the page is left as it is: checking the others
			// would promote another device's hero and take `high` from this
			// one's. In a copy every device shares, or with no measurement,
			// every marked item is checked.
			$result = array( $html, '' );
			$agreed = '' !== $measured_url ? self::measured_agreement( $measured_url, $supplied, $device ) : null;
			if ( null !== $agreed && isset( $marked[ $agreed ] ) ) {
				$wanted = array( $marked[ $agreed ] + array( 'action' => 'promote' ) );
				foreach ( $marked as $at => $candidate ) {
					if ( $at !== $agreed && '' !== $candidate['media'] ) {
						$wanted[] = $candidate + array( 'action' => 'lazy' );
					}
				}
				$result = self::build_matched_preload( $html, $wanted, $exclusions );
			}
			if ( empty( $result[2] ) && ( '' === $device || null === $agreed || ! isset( $marked[ $agreed ] ) ) ) {
				$result = self::build_matched_preload( $html, array_values( $marked ), $exclusions );
			}
			$hints = $preload . ( self::preload_covered( $preload, $result[1] ) ? '' : $result[1] );
			return array( $result[0], $hints, ! empty( $result[2] ), true );
		}

		// The measured main image of this page copy wins when it agrees with
		// the supplied answer and one current <img> still shows it. Otherwise
		// the page gets what it gets with measured loading off. (#822)
		//
		// The preload keeps the `media` of the answer it agrees with: a copy
		// chosen by user agent can still reach another width. Each other
		// scoped <img> of that answer, the other device's hero, is made lazy
		// again where the Lazy module allows it, so this device does not
		// download it.
		$agreed = '' !== $measured_url ? self::measured_agreement( $measured_url, $supplied, $device ) : null;
		if ( null !== $agreed ) {
			$wanted = array(
				array(
					'url'    => $measured_url,
					'kind'   => 'img',
					'media'  => $agreed >= 0 ? (string) ( $supplied[ $agreed ]['media'] ?? '' ) : '',
					'action' => 'promote',
				),
			);
			foreach ( (array) $supplied as $at => $candidate ) {
				if ( $at !== $agreed && 'img' === $candidate['kind'] && '' !== $candidate['media'] ) {
					$wanted[] = $candidate + array( 'action' => 'lazy' );
				}
			}
			$result = self::build_matched_preload( $html, $wanted, $exclusions );
			if ( ! empty( $result[2] ) ) {
				return array( $result[0], $result[1], true, true );
			}
		}

		if ( null !== $supplied ) {
			return self::build_supplied_preload( $html, $supplied, self::$bounded );
		}

		$preload = '';

		// Existing links cover only equivalent fetch intents. Reprocessing HTML
		// whose loading attributes changed can still select a different winner.
		$existing = $html;

		// PASS 1 — collect every eligible <img> and score it.
		//
		// This used to preload the first N eligible tags in DOCUMENT ORDER.
		// Position is not a proxy for rendered size: on real pages the first
		// images are header chrome, breadcrumbs or badge rows, and the actual
		// LCP element is a hero further down. Preloading the wrong image gains
		// nothing — it just adds a high-priority request competing with the
		// one that matters, and the feature reported success either way. The
		// marker list and size gate were heuristics layered on top of the
		// wrong primitive rather than replacing it. (#96)
		$candidates  = array();
		// Markup hidden on arrival (a closed <details>, `hidden`, inline
		// display:none) cannot paint as LCP either. Preloading the hero of a
		// closed accordion spent the page's one High fetch on it. (#558)
		// Found on first use: a page whose images and backgrounds never reach
		// the check (none, or none with a URL) does not pay for the scans.
		// (#1028)
		$skip_ranges = null;
		// <img> indexes that can't be the LCP however they are marked: chrome,
		// hidden, or a logo/icon. Only these give up a stray `high`. (#558)
		$ruled_out = array();
		// Measured loading indexes real tags, so the pick must count the same
		// ones: an image template kept as script text took the `high` meant
		// for the real image with its URL. (#822)
		$real   = $by_size || self::$bounded;
		$images = self::image_tags( $html, $real );
		$visible = 0;
		$turbo_ranges = $by_size ? self::turbo_ranges( $html ) : array();
		foreach ( $images as $index => $match ) {
			[ $tag, $offset ] = $match;
			$rank_tag = $by_size ? self::quote_image_attributes( $tag ) : $tag;

			// Skip anything the user excluded.
			$excluded = self::matches_any( $tag, $exclusions );
			if ( ! $by_size && $excluded ) {
				continue;
			}

			// An image inside <footer>/<nav>/<aside> is site chrome by
			// construction — a footer brand strip or FAQ illustration can
			// never be the LCP element, whatever size it declares. On the
			// FBS-84576 repro these decoys outranked the real hero three
			// times on one layout.
			$skip_ranges = $skip_ranges ?? self::skip_ranges( $html );
			if ( self::offset_in_ranges( $offset, $skip_ranges ) || self::tag_hidden( $tag, 'img' ) ) {
				if ( ! $excluded ) {
					$ruled_out[ $index ] = true;
				}
				continue;
			}
			++$visible;
			if ( $excluded ) {
				continue;
			}
			$width = self::declared_dimension( $rank_tag, 'width' );
			$height = self::declared_dimension( $rank_tag, 'height' );
			$declared = $width > 0 && $height > 0;

			// Core can mark a real hero lazy by its position in the content.
			// The opt-in admits only early, sized images outside deferred
			// sections; the default retains the lazy exclusion. (#593)
			if ( 'lazy' === strtolower( self::attr( $rank_tag, 'loading' ) )
				&& ( ! $by_size || ! $declared || $visible > self::LAZY_RANK_WINDOW || self::offset_in_ranges( $offset, $turbo_ranges ) )
			) {
				continue;
			}

			// Resolve the EFFECTIVE image URL. Page builders + JS lazy
			// loaders park a placeholder (a data: URI or a 1px spacer) in
			// `src` and the real URL in `data-src`, so the hero the browser
			// actually paints is behind data-src. (FBS-83553 H1)
			[ $src, $srcset, $sizes ] = self::effective_image_src( $rank_tag );
			if ( '' === $src ) {
				continue; // no real URL (pure data-URI spacer, no data-src).
			}

			// Chrome markers / explicit opt-out / obviously-tiny images
			// never compete. (FBS-83553 H1 "logo before hero".)
			if ( self::looks_too_small( $rank_tag ) ) {
				$ruled_out[ $index ] = true;
				continue;
			}

			$candidates[] = array(
				'tag'    => $tag,
				'src'    => $src,
				'srcset' => $srcset,
				'sizes'  => $sizes,
				'score'  => $by_size && $declared
					? (float) $width * $height * self::position_weight( $index )
					: self::weighted_score( self::lcp_score( $rank_tag, $srcset ), $rank_tag, $index ),
				'order'  => $index,
				'offset' => $offset,
			);
		}

		// PASS 1b — the same for CSS background images.
		//
		// On a page builder the hero is usually a background-image on the
		// section, not an <img>, so an <img>-only candidate set never contained
		// the element that actually paints as LCP. It preloaded whatever <img>
		// happened to be there — measured at 0ms against the feature switched
		// off, while spending a high-priority fetch on the critical path — or,
		// on a page with no <img> at all, emitted nothing. (#247)
		// Measured loading reads real elements only, so the other kinds of
		// hero must come from real elements too: a hero template kept as
		// script text took the preload. (#822)
		$real_at = self::$bounded ? array_column( self::real_tags( $html, array() ), 0, 1 ) : null;
		foreach ( self::background_candidates( $html, $exclusions, $skip_ranges, $real_at ) as $bg ) {
			$candidates[] = $bg;
		}

		// PASS 1c — <video poster="…">. A full-screen hero video paints its
		// poster first, and that first frame IS the LCP; measured on a live
		// page, a preloaded poster cut the LCP load delay from 1.5 s to 21 ms.
		foreach ( self::video_poster_candidates( $html, $exclusions, $skip_ranges, $real_at ) as $vp ) {
			$candidates[] = $vp;
		}

		// PASS 1d — background rules in inline <style> blocks. Page builders
		// put the hero's background-image in generated per-post CSS printed
		// inline (Elementor's `.elementor-N .elementor-element-X` rules), not
		// in a style attribute — so PASS 1b never saw the element that
		// actually paints as LCP on five of seven measured sites. External
		// stylesheets stay out for the same reasons as before (#247): fetching
		// CSS from an output-buffer pass costs more than the preload saves.
		foreach ( self::style_block_candidates( $html, $exclusions, $skip_ranges, $real_at ) as $sb ) {
			$candidates[] = $sb;
		}

		// A background video with no poster, ahead of every candidate, is the
		// hero. Nothing in its box is preloadable, and every image after it
		// sits lower on the page. Preloading the first of those spent the one
		// high-priority fetch on an image below the fold, ahead of the CSS.
		// Those images also give up a stray `high` from the lazy pass.
		$video_at = self::background_video_offset( $html, $skip_ranges, $real_at );
		if ( null !== $video_at ) {
			foreach ( $candidates as $i => $c ) {
				if ( $c['offset'] > $video_at ) {
					if ( empty( $c['background'] ) ) {
						$ruled_out[ $c['order'] ] = true;
					}
					unset( $candidates[ $i ] );
				}
			}
		}

		if ( empty( $candidates ) ) {
			if ( null !== $video_at ) {
				$html = self::demote_images( $html, $ruled_out, $real ? $images : null );
			}
			return array( $html, '' );
		}

		// Rank by score, biggest first. Document order breaks ties, so two
		// equally-sized images (or two of unknown size) keep the previous
		// first-wins behaviour — the change only matters when we can actually
		// tell one is larger.
		usort(
			$candidates,
			static function ( array $a, array $b ) {
				if ( $a['score'] === $b['score'] ) {
					return $a['order'] <=> $b['order'];
				}
				return $b['score'] <=> $a['score'];
			}
		);

		// One preload per image. With "Images to preload" above 1, a loop that
		// repeats one picture (a store's placeholder in every card) took every
		// slot with the same file. (#702)
		$winners = array();
		foreach ( $candidates as $c ) {
			if ( count( $winners ) >= $count ) {
				break;
			}
			foreach ( $winners as $w ) {
				if ( self::same_url( (string) $c['src'], (string) $w['src'] ) ) {
					continue 2;
				}
			}
			$winners[] = $c;
		}

		// PASS 2 — emit the preload links and promote the winning tags.
		$chosen = array();
		foreach ( $winners as $w ) {
			// Idempotency: if this src is already the target of a
			// rel="preload" as="image" link, still promote the tag but don't
			// emit a duplicate <link>.
			// A document-relative src (`images/hero.jpg`) left esc_url() as
			// `http://images/hero.jpg`, a fetch to a host named `images`. The
			// tag is still promoted; only the link is left out.
			$linkable = (bool) preg_match( '#^(?:https?:)?/#i', html_entity_decode( (string) $w['src'], ENT_QUOTES ) );
			$intent   = $linkable ? self::preload_link( $w['src'], $w['srcset'], $w['sizes'], empty( $w['background'] ) ? 'img' : 'background' ) : '';
			if ( $linkable && ! self::preload_covered( $existing . $preload, $intent ) ) {
				$preload .= $intent;
			}
			// Only <img> winners are promoted in PASS 2 — there is no
			// fetchpriority/loading attribute to fix on a background element,
			// and its `order` is offset past every <img> index precisely so it
			// can never select one for rewriting.
			if ( empty( $w['background'] ) ) {
				$chosen[ $w['order'] ] = true;
			}
		}

		// Rewrite only the winning tags. Counting occurrences rather than
		// matching on tag text, because the same markup can legitimately
		// appear more than once on a page and only the ranked instance should
		// be promoted.
		//
		// When an <img> wins, it is the page's one High image, so an image
		// that can't be the LCP (a logo, an icon, a hidden panel, chrome)
		// gives up any `high` it carries. That is usually the lazy pass handing
		// its slot to the first image in the_content. An image that merely scored
		// lower, or that the user kept out of the pick, keeps its hint: the
		// ranking can be wrong, and core or the theme may have named the real
		// hero. (#558)
		//
		// Two more kinds of image provably can't be the LCP once an <img>
		// has won, so they lose `high` too (#702): another copy of an image
		// already holding it (theme cards print a thumbnail twice, one copy
		// hidden by CSS, and a WooCommerce loop repeats the placeholder in
		// every card, 19 `high` images on one page), and an image whose
		// declared size is smaller than the winner's. An image with no
		// declared size keeps its hint, for the reason above.
		$demote = ! empty( $chosen ) || null !== $video_at ? $ruled_out : array();
		$winner = self::winner_facts( $images, $chosen );
		$kept   = array();
		$seen   = -1;
		$rewrite = static function ( array $m ) use ( &$seen, &$kept, $chosen, $demote, $winner, $exclusions, $by_size ) {
			++$seen;
			if ( ! isset( $chosen[ $seen ] ) ) {
				if ( ! self::holds_high( $m[0] ) ) {
					return $m[0];
				}
				$src  = self::effective_image_src( $m[0] )[0];
				$key  = html_entity_decode( $src, ENT_QUOTES );
				$lose = isset( $demote[ $seen ] );
				// An image the user kept out of the pick keeps its hint.
				if ( ! $lose && null !== $winner && ! self::matches_any( $m[0], $exclusions ) ) {
					$lose = ( '' !== $src && ( self::same_url( $src, $winner['src'] ) || isset( $kept[ $key ] ) ) )
						|| self::provably_smaller( $m[0], $winner );
				}
				if ( $lose ) {
					return self::without_high( $m[0] );
				}
				if ( '' !== $src ) {
					$kept[ $key ] = true;
				}
				return $m[0];
			}
			// Add fetchpriority="high" AND remove any loading="lazy" the
			// theme / WP core left on the LCP image. fetchpriority="high"
			// with loading="lazy" is contradictory — the browser can still
			// defer a lazy image, so preloading it while it stays lazy wins
			// nothing. Stripping lazy is what actually lets the preload land.
			return self::promote_lcp_img( $by_size ? self::quote_image_attributes( $m[0] ) : $m[0] );
		};
		$html = $real ? self::rewrite_tags( $html, $images, $rewrite ) : preg_replace_callback( '#<img\b[^>]*>#i', $rewrite, $html );

		return array( (string) $html, $preload );
	}

	/**
	 * Every <img> tag with its byte offset, in document order.
	 *
	 * @param bool $real Count only real tags, as real_tags() reads them.
	 * @return array<int,array{0:string,1:int}>
	 */
	private static function image_tags( string $html, bool $real ): array {
		if ( $real ) {
			return self::real_tags( $html, array( 'img' ) );
		}
		return preg_match_all( '#<img\b[^>]*>#i', $html, $matches, PREG_OFFSET_CAPTURE ) ? $matches[0] : array();
	}

	/**
	 * Apply a tag callback to the given tags by offset, so text outside them
	 * that merely looks like a tag is never edited.
	 *
	 * @param array<int,array{0:string,1:int}> $tags     From image_tags().
	 * @param callable(array):string           $callback Receives array( tag, offset ).
	 */
	private static function rewrite_tags( string $html, array $tags, callable $callback ): string {
		$edits = array();
		foreach ( $tags as $tag ) {
			$new = $callback( $tag );
			if ( $new !== $tag[0] ) {
				$edits[] = array( $tag[1], strlen( $tag[0] ), $new );
			}
		}
		return self::apply_edits( $html, $edits );
	}

	/**
	 * Replace byte ranges in one pass: the unchanged slices and the
	 * replacements are joined once, so many edits cost one copy instead of
	 * one copy each.
	 *
	 * @param array<int,array{0:int,1:int,2:string}> $edits Offset, length and replacement, in order and not overlapping.
	 */
	private static function apply_edits( string $text, array $edits ): string {
		if ( empty( $edits ) ) {
			return $text;
		}
		$parts = array();
		$pos   = 0;
		foreach ( $edits as [ $at, $length, $with ] ) {
			$parts[] = substr( $text, $pos, $at - $pos );
			$parts[] = $with;
			$pos     = $at + $length;
		}
		$parts[] = substr( $text, $pos );
		return implode( '', $parts );
	}

	/**
	 * The src and declared area of the first winning <img>, or null when no
	 * <img> won.
	 *
	 * @param array<int,array{0:string,1:int}> $images Image tags and offsets.
	 * @param array<int,bool>   $chosen Winning <img> indexes.
	 * @return array{src:string,area:int}|null
	 */
	private static function winner_facts( array $images, array $chosen ): ?array {
		if ( empty( $chosen ) ) {
			return null;
		}
		$index = (int) min( array_keys( $chosen ) );
		if ( ! isset( $images[ $index ] ) ) {
			return null;
		}
		$tag = $images[ $index ][0];
		return array(
			'src'    => self::effective_image_src( $tag )[0],
			'width'  => self::declared_dimension( $tag, 'width' ),
			'height' => self::declared_dimension( $tag, 'height' ),
		);
	}

	/**
	 * Whether an image is certainly drawn smaller than the winner, so its
	 * `high` competes for nothing.
	 *
	 * `width`/`height` are the file's own size, not the drawn size, so they
	 * alone prove little: a phone-only hero is narrower than the desktop one
	 * and is still the LCP on phones, and a featured image with
	 * `sizes="100vw"` is drawn full width whatever its attributes say. So
	 * it takes all of: smaller in both directions, no `vw` in `sizes`, and
	 * no `srcset` candidate as wide as the winner. Unknown sizes keep the
	 * hint, as #558 intends.
	 *
	 * @param string                                   $tag    The <img> tag.
	 * @param array{src:string,width:int,height:int}   $winner From winner_facts().
	 */
	private static function provably_smaller( string $tag, array $winner ): bool {
		$w = self::declared_dimension( $tag, 'width' );
		$h = self::declared_dimension( $tag, 'height' );
		if ( 0 === $w || 0 === $h || 0 === $winner['width'] || 0 === $winner['height'] ) {
			return false;
		}
		if ( $w >= $winner['width'] || $h >= $winner['height'] ) {
			return false;
		}
		if ( false !== stripos( self::effective_image_src( $tag )[2], 'vw' ) ) {
			return false;
		}
		if ( preg_match_all( '/\s(\d+)w\b/', ' ' . self::effective_image_src( $tag )[1], $widths ) ) {
			if ( max( array_map( 'intval', $widths[1] ) ) >= $winner['width'] ) {
				return false;
			}
		}
		return true;
	}

	/** A width or height attribute in pixels, or 0 when missing or not a number (`100%`). */
	private static function declared_dimension( string $tag, string $name ): int {
		$value = trim( self::attr( $tag, $name ) );
		return is_numeric( $value ) && (float) $value > 0 ? (int) $value : 0;
	}

	/** Let the opt-in read unquoted values without changing the default attribute reader. */
	private static function quote_image_attributes( string $tag ): string {
		if ( self::$bounded ) {
			$edits = array();
			foreach ( self::attribute_spans( $tag ) as [ , $value, , $end, , $raw ] ) {
				if ( $raw >= 0 && $raw < $end && '"' !== $tag[ $raw ] && "'" !== $tag[ $raw ] ) {
					$edits[] = array( $raw, $end - $raw, '"' . htmlspecialchars( $value, ENT_QUOTES, 'UTF-8', false ) . '"' );
				}
			}
			return self::apply_edits( $tag, $edits );
		}
		return (string) preg_replace_callback(
			'#\s([^\s=/>"\']+)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#',
			static function ( array $attribute ): string {
				$value = $attribute[2];
				if ( '"' === $value[0] || "'" === $value[0] ) {
					return $attribute[0];
				}
				return ' ' . $attribute[1] . '="' . htmlspecialchars( $value, ENT_QUOTES, 'UTF-8', false ) . '"';
			},
			$tag
		);
	}

	/**
	 * Byte offset of the first visible background video with no poster, or
	 * null when the page has none.
	 *
	 * @param string                        $html        Full page HTML.
	 * @param array<int,array{0:int,1:int}>|null $skip_ranges Chrome and hidden spans; null to find them on first use.
	 * @param array<int,string>|null        $real_at     Real tags by offset, or null to read every match.
	 */
	private static function background_video_offset( string $html, ?array $skip_ranges, ?array $real_at = null ): ?int {
		$body = stripos( $html, '<body' );
		$from = false === $body ? 0 : $body;
		if ( null !== $real_at ) {
			$videos = array_filter( self::real_elements( $real_at, 'video' ), static fn( array $v ): bool => $v[1] >= $from );
		} elseif ( preg_match_all( '#<video\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE, $from ) ) {
			$videos = $m[0];
		} else {
			return null;
		}
		foreach ( $videos as [ $tag, $offset ] ) {
			if ( self::offset_in_ranges( $offset, $skip_ranges ?? self::skip_ranges( $html ) ) || self::tag_hidden( $tag, 'video' ) ) {
				continue;
			}
			if ( self::background_video_without_poster( $tag ) ) {
				return $offset;
			}
		}
		return null;
	}

	/**
	 * Strip fetchpriority="high" from the <img> tags at the given indexes.
	 *
	 * @param string            $html    Page HTML.
	 * @param array<int,bool>   $indexes <img> indexes, in document order.
	 * @param array<int,array{0:string,1:int}>|null $images The tags those indexes
	 *                                                      count, when not every raw `<img>`.
	 */
	private static function demote_images( string $html, array $indexes, ?array $images = null ): string {
		if ( empty( $indexes ) ) {
			return $html;
		}
		if ( null !== $images ) {
			// Ranking skips comments and other inert markup, so a raw count
			// here would take `high` from the wrong tag.
			$edits = array();
			foreach ( $images as $index => $image ) {
				if ( isset( $indexes[ $index ] ) ) {
					$edits[] = array( $image[1], strlen( $image[0] ), self::without_high( $image[0] ) );
				}
			}
			return self::apply_edits( $html, $edits );
		}
		$seen = -1;
		$out  = preg_replace_callback(
			'#<img\b[^>]*>#i',
			static function ( array $m ) use ( &$seen, $indexes ) {
				++$seen;
				return isset( $indexes[ $seen ] ) ? self::without_high( $m[0] ) : $m[0];
			},
			$html
		);
		return null === $out ? $html : $out;
	}

	/**
	 * An <img> tag with any `fetchpriority="high"` removed.
	 *
	 * @param string $tag The tag.
	 * @return string
	 */
	private static function without_high( string $tag ): string {
		if ( ! self::holds_high( $tag ) ) {
			return $tag;
		}
		if ( self::$bounded ) {
			// The browser reads the first copy of an attribute, so a second
			// `fetchpriority="high"` takes over once the first goes. Every
			// copy goes. (#822)
			return self::remove_attribute( $tag, 'fetchpriority', '', -1 );
		}
		return (string) preg_replace( '#\s*(?<![-\w])fetchpriority\s*=\s*(["\']?)high\1#i', '', $tag, 1 );
	}

	/**
	 * Whether an <img> asks for high priority. With measured loading on, the
	 * value is read as the browser reads it, character references decoded.
	 *
	 * @param string $tag The tag.
	 */
	private static function holds_high( string $tag ): bool {
		$value = self::attr( $tag, 'fetchpriority' );
		return self::$bounded ? self::is_high( $value ) : 'high' === strtolower( $value );
	}

	/**
	 * Whether a `fetchpriority` value reads as `high` to the browser. Numeric
	 * character references count without their `;`, as the HTML tokenizer
	 * reads them; html_entity_decode() needs it. (#822)
	 *
	 * @param string $value The raw attribute value.
	 */
	private static function is_high( string $value ): bool {
		$value = (string) preg_replace_callback(
			'/&#(?:[xX]([0-9a-fA-F]+)|([0-9]+));?/',
			static function ( array $m ): string {
				return html_entity_decode( '&#' . ( '' !== $m[1] ? 'x' . $m[1] : $m[2] ) . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			},
			$value
		);
		return 'high' === strtolower( html_entity_decode( $value, ENT_QUOTES ) );
	}

	/**
	 * Collect CSS `background-image` heroes as LCP candidates.
	 *
	 * Only INLINE `style` attributes are read. A background declared in an
	 * external stylesheet is invisible here by design: resolving it would mean
	 * fetching and parsing CSS from inside an output-buffer pass, and the URL a
	 * selector resolves to depends on cascade order we cannot evaluate from
	 * markup. Builders that put the hero in a generated per-post stylesheet are
	 * therefore still unserved — worth doing, but not at this cost. (#247)
	 *
	 * Scores are the element's declared pixel area so a background competes
	 * against an <img> in the SAME units — the whole point being that the
	 * bigger of the two should win regardless of which kind it is.
	 *
	 * @param string                    $html        Full page HTML.
	 * @param string[]                  $exclusions  Substring patterns the user excluded.
	 * @param array<int,array{0:int,1:int}>|null $skip_ranges Byte ranges of chrome containers; null to find them on first use.
	 * @param array<int,string>|null        $real_at     Real tags by offset, or null to read every match.
	 * @return array<int,array{tag:string,src:string,srcset:string,sizes:string,score:float,order:int,background:bool}>
	 */
	private static function background_candidates( string $html, array $exclusions, ?array $skip_ranges, ?array $real_at = null ): array {
		if ( null !== $real_at ) {
			$tags = self::real_elements( $real_at, 'div|section|header|figure|a|span|li|main|article|aside' );
		} elseif ( preg_match_all( '#<(?:div|section|header|figure|a|span|li|main|article|aside)\b[^>]*\sstyle\s*=\s*(?:"[^"]*+"|\'[^\']*+\')[^>]*+>#i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			// The value runs to its first closing quote, as `(["\']).*?\1`
			// read it once a `>` follows, which it must for any match. (#1028)
			$tags = $matches[0];
		} else {
			return array();
		}

		$found = array();
		foreach ( $tags as $index => $match ) {
			[ $tag, $offset ] = $match;

			$style = null !== $real_at ? ( self::tag_attrs( $tag )['style'] ?? '' ) : self::attr( $tag, 'style' );
			if ( '' === $style || false === stripos( $style, 'background' ) ) {
				continue;
			}

			$src = self::background_url( $style );
			if ( '' === $src ) {
				continue;
			}

			// The same chrome-container gate as <img>: a background painted
			// inside <footer>/<nav>/<aside> is never the hero. (FBS-84576)
			// Checked after the URL, so the ranges are found only when a
			// background could be a candidate.
			if ( self::offset_in_ranges( $offset, $skip_ranges ?? self::skip_ranges( $html ) ) ) {
				continue;
			}

			foreach ( $exclusions as $needle ) {
				if ( '' !== $needle && false !== stripos( $tag, $needle ) ) {
					continue 2;
				}
			}

			// Same chrome/opt-out gates as <img>. A logo painted as a background
			// is no more the hero than a logo in an <img>.
			if ( self::looks_too_small( $tag ) ) {
				continue;
			}

			$area = self::style_area( $style );
			if ( 0 === $area ) {
				// Nothing readable. Deliberately non-zero for the same reason
				// UNKNOWN_SIZE_SCORE is: an unmeasurable background must still
				// beat nothing on a page that declares no sizes at all, while
				// losing to anything we can actually measure.
				$area = self::UNKNOWN_SIZE_SCORE;
			}

			$found[] = array(
				'tag'        => $tag,
				'src'        => $src,
				'srcset'     => '',
				'sizes'      => '',
				'score'      => (float) $area,
				// Offset so a background never ties ahead of an <img> that
				// appeared earlier in the document; ties still break on order.
				'order'      => 100000 + $index,
				'offset'     => $offset,
				'background' => true,
			);
		}

		return $found;
	}

	/**
	 * Collect `<video poster="…">` first frames as LCP candidates.
	 *
	 * The poster is what the viewer sees until (and unless) the video plays —
	 * on a background-video hero, delayed by the Lazy module, it is the ONLY
	 * frame the initial paint has. Scored like a background: the element's
	 * declared inline-style area, or the unknown-size floor, with the order
	 * offset past every <img> so a poster never ties ahead of one.
	 *
	 * @param string                        $html        Full page HTML.
	 * @param string[]                      $exclusions  Substring patterns the user excluded.
	 * @param array<int,array{0:int,1:int}>|null $skip_ranges Byte ranges of chrome containers; null to find them on first use.
	 * @param array<int,string>|null        $real_at     Real tags by offset, or null to read every match.
	 * @return array<int,array{tag:string,src:string,srcset:string,sizes:string,score:float,order:int,background:bool}>
	 */
	private static function video_poster_candidates( string $html, array $exclusions, ?array $skip_ranges, ?array $real_at = null ): array {
		$videos = array();
		if ( null !== $real_at ) {
			foreach ( self::real_elements( $real_at, 'video' ) as $video ) {
				$videos[] = array( $video[0], $video[1], self::tag_attrs( $video[0] )['poster'] ?? '' );
			}
		} elseif ( preg_match_all( '#<video\b[^>]*\bposter\s*=\s*(["\'])(.*?)\1[^>]*>#i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[0] as $index => $match ) {
				$videos[] = array( $match[0], $match[1], $matches[2][ $index ][0] );
			}
		}

		$found = array();
		foreach ( $videos as $index => [ $tag, $offset, $poster ] ) {
			$src = trim( html_entity_decode( $poster, ENT_QUOTES ) );
			if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
				continue;
			}
			if ( self::offset_in_ranges( $offset, $skip_ranges ?? self::skip_ranges( $html ) ) ) {
				continue;
			}
			foreach ( $exclusions as $needle ) {
				if ( '' !== $needle && false !== stripos( $tag, $needle ) ) {
					continue 2;
				}
			}
			if ( self::looks_too_small( $tag ) ) {
				continue;
			}

			$area = self::style_area( self::attr( $tag, 'style' ) );
			if ( 0 === $area ) {
				$area = self::UNKNOWN_SIZE_SCORE;
			}

			$found[] = array(
				'tag'        => $tag,
				'src'        => $src,
				'srcset'     => '',
				'sizes'      => '',
				'score'      => (float) $area,
				'order'      => 100000 + $index,
				'offset'     => $offset,
				'background' => true,
			);
		}

		return $found;
	}

	/**
	 * How many <style>-block background rules are considered per page. The
	 * scan is linear, but each rule costs one class-lookup pass over the
	 * body, so a pathological page (thousands of generated rules) is capped
	 * rather than trusted.
	 */
	private const STYLE_RULE_BUDGET = 40;

	/**
	 * Collect background-image rules from inline <style> blocks whose
	 * selector matches an element in the body.
	 *
	 * The match is deliberately narrow: the rule's RIGHTMOST simple selector
	 * must carry a class or id, and the first element in the body bearing it
	 * (outside chrome containers) is taken as the painted element. Rules
	 * inside @media (or any other at-rule block) are skipped — a desktop-only
	 * background preloaded on mobile is a wasted high-priority fetch, and the
	 * markup gives no viewport to resolve the query against.
	 *
	 * @param string                        $html        Full page HTML.
	 * @param string[]                      $exclusions  Substring patterns the user excluded.
	 * @param array<int,array{0:int,1:int}>|null $skip_ranges Byte ranges of chrome containers; null to find them on first use.
	 * @param array<int,string>|null        $real_at     Real tags by offset, or null to read every match.
	 * @return array<int,array{tag:string,src:string,srcset:string,sizes:string,score:float,order:int,background:bool}>
	 */
	private static function style_block_candidates( string $html, array $exclusions, ?array $skip_ranges, ?array $real_at = null ): array {
		$bodies = array();
		if ( null === $real_at ) {
			// Each body runs to the first closing tag, as `(.*?)` read it,
			// without stepping through the CSS one byte at a time. (#1028)
			if ( preg_match_all( '#<style\b[^>]*+>((?:[^<]++|<(?!/style\s*>))*+)</style\s*>#i', $html, $blocks ) ) {
				$bodies = $blocks[1];
			}
		} else {
			// Each real <style> is read from its own opening tag. A "<style>"
			// kept as script or comment text has no closing tag of its own, so
			// a page-wide match would run on to the next real block's end and
			// hide that block. (#822)
			foreach ( $real_at as $at => $tag ) {
				if ( ! preg_match( '#^<style\b#i', $tag ) ) {
					continue;
				}
				$start = $at + strlen( $tag );
				$end   = self::raw_text_close( $html, $start, 'style' );
				if ( null !== $end ) {
					$bodies[] = substr( $html, $start, $end - $start );
				}
			}
		}

		$found  = array();
		$budget = self::STYLE_RULE_BUDGET;
		foreach ( $bodies as $block ) {
			if ( $budget <= 0 ) {
				break;
			}
			$css = self::strip_at_rule_blocks( $block );
			if ( false === stripos( $css, 'url(' ) ) {
				continue;
			}
			// One flat rule at a time: selector list up to '{', body to '}'.
			if ( ! preg_match_all( '#(?:^|})\s*([^{}]{1,512})\{([^{}]*)\}#s', $css, $rules, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $rules as $rule ) {
				if ( $budget <= 0 ) {
					break 2;
				}
				if ( false === stripos( $rule[2], 'url(' ) ) {
					continue;
				}
				$src = self::background_url( $rule[2] );
				if ( '' === $src ) {
					continue;
				}
				--$budget;
				// First selector of the list, rightmost compound of it.
				$selector = trim( (string) strtok( $rule[1], ',' ) );
				$parts    = preg_split( '#[\s>+~]+#', $selector );
				$last     = (string) end( $parts );
				// The last class or id token of that compound. Pseudo-classes
				// (:hover, ::before) mean the background is not the initial
				// paint, so they disqualify the rule.
				if ( false !== strpos( $last, ':' ) ) {
					continue;
				}
				if ( ! preg_match( '#([.\#])([-\w]+)$#', $last, $tok ) ) {
					continue;
				}
				$el = '.' === $tok[1]
					? self::first_element_with_class( $html, $tok[2], $skip_ranges, $real_at )
					: self::first_element_with_id( $html, $tok[2], $skip_ranges, $real_at );
				if ( null === $el ) {
					continue;
				}
				[ $tag, $offset ] = $el;
				foreach ( $exclusions as $needle ) {
					if ( '' !== $needle && false !== stripos( $tag, $needle ) ) {
						continue 2;
					}
				}
				if ( self::looks_too_small( $tag ) ) {
					continue;
				}
				$area = self::style_area( self::attr( $tag, 'style' ) );
				if ( 0 === $area ) {
					$area = self::UNKNOWN_SIZE_SCORE;
				}
				$found[] = array(
					'tag'        => $tag,
					'src'        => $src,
					'srcset'     => '',
					'sizes'      => '',
					'score'      => (float) $area,
					// Offset past the inline-style backgrounds: a rule-matched
					// background is one inference step less certain, so it must
					// never tie ahead of one read straight off the element.
					'order'      => 200000 + $offset,
					'offset'     => $offset,
					'background' => true,
				);
			}
		}

		return $found;
	}

	/**
	 * CSS with every at-rule BLOCK (@media, @supports, @container, …) removed,
	 * by brace depth — a regex cannot pair nested braces. Flat at-rules
	 * (@import, @charset) have no block and pass through harmlessly.
	 */
	private static function strip_at_rule_blocks( string $css ): string {
		$out = '';
		$len = strlen( $css );
		$i   = 0;
		while ( $i < $len ) {
			$at = strpos( $css, '@', $i );
			if ( false === $at ) {
				return $out . substr( $css, $i );
			}
			$brace = strpos( $css, '{', $at );
			$semi  = strpos( $css, ';', $at );
			$out  .= substr( $css, $i, $at - $i );
			if ( false === $brace || ( false !== $semi && $semi < $brace ) ) {
				// Flat at-rule — skip to its semicolon (or end).
				$i = false === $semi ? $len : $semi + 1;
				continue;
			}
			// Block at-rule — skip to its matching close brace.
			// Brace to brace, not byte by byte. (#1028)
			$depth = 1;
			$i     = $brace + 1;
			while ( $i < $len && $depth > 0 ) {
				$i += strcspn( $css, '{}', $i );
				if ( $i >= $len ) {
					break;
				}
				$depth += '{' === $css[ $i ] ? 1 : -1;
				++$i;
			}
		}
		return $out;
	}

	/**
	 * The first element in the BODY carrying $class (outside chrome ranges),
	 * as [tag, offset], or null. Body-only, so a head <meta> can never match
	 * and a hit's offset is comparable with the chrome ranges.
	 *
	 * @return array{0:string,1:int}|null
	 */
	private static function first_element_with_class( string $html, string $class, ?array $skip_ranges, ?array $real_at = null ): ?array {
		$body = stripos( $html, '<body' );
		$from = false === $body ? 0 : $body;
		if ( null !== $real_at ) {
			// Real tags only, with the class read from the class attribute:
			// it may also sit in another attribute's quoted text, and a quoted
			// ">" would end a page-wide match early.
			foreach ( $real_at as $at => $tag ) {
				if ( $at < $from || false === stripos( $tag, $class ) || self::offset_in_ranges( $at, $skip_ranges ?? self::skip_ranges( $html ) ) ) {
					continue;
				}
				if ( in_array( $class, preg_split( '/\s+/', self::tag_attrs( $tag )['class'] ?? '' ), true ) ) {
					return array( $tag, $at );
				}
			}
			return null;
		}
		if ( ! preg_match_all( '#<[a-z][^>]*\bclass\s*=\s*(["\'])[^"\']*(?<![-\w])' . preg_quote( $class, '#' ) . '(?![-\w])[^"\']*\1[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE, $from ) ) {
			return null;
		}
		foreach ( $m[0] as $match ) {
			if ( ! self::offset_in_ranges( $match[1], $skip_ranges ?? self::skip_ranges( $html ) ) ) {
				return array( $match[0], $match[1] );
			}
		}
		return null;
	}

	/**
	 * The first element carrying id="$id" (outside chrome ranges), as
	 * [tag, offset], or null.
	 *
	 * @return array{0:string,1:int}|null
	 */
	private static function first_element_with_id( string $html, string $id, ?array $skip_ranges, ?array $real_at = null ): ?array {
		$body = stripos( $html, '<body' );
		$from = false === $body ? 0 : $body;
		if ( null !== $real_at ) {
			foreach ( $real_at as $at => $tag ) {
				if ( $at >= $from && false !== stripos( $tag, $id ) && $id === ( self::tag_attrs( $tag )['id'] ?? null ) ) {
					return self::offset_in_ranges( $at, $skip_ranges ?? self::skip_ranges( $html ) ) ? null : array( $tag, $at );
				}
			}
			return null;
		}
		if ( ! preg_match( '#<[a-z][^>]*\bid\s*=\s*(["\'])' . preg_quote( $id, '#' ) . '\1[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE, $from ) ) {
			return null;
		}
		if ( self::offset_in_ranges( $m[0][1], $skip_ranges ?? self::skip_ranges( $html ) ) ) {
			return null;
		}
		return array( $m[0][0], $m[0][1] );
	}

	/**
	 * Pull a real image URL out of a `background`/`background-image` declaration.
	 *
	 * Returns '' for anything with nothing to fetch: a gradient (which is a
	 * background-image but not a resource), a data: URI, or `none`.
	 */
	private static function background_url( string $style ): string {
		// Decode BEFORE parsing. Builders emit the url() quotes HTML-encoded
		// inside a style attribute (url(&quot;/hero.jpg&quot;)), and `&quot;`
		// carries a semicolon — so splitting the declaration on `;` first
		// truncated the value to `url(&quot` and found no URL at all.
		$style = html_entity_decode( $style, ENT_QUOTES );

		if ( ! preg_match( '#background(?:-image)?\s*:\s*((?:[^;\'"]|"[^"]*"|\'[^\']*\')+)#i', $style, $decl ) ) {
			return '';
		}
		if ( ! preg_match( '#url\(\s*(["\']?)(.*?)\1\s*\)#is', $decl[1], $m ) ) {
			return '';
		}
		$url = trim( $m[2] );
		if ( '' === $url || 0 === stripos( $url, 'data:' ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Declared pixel area from an inline style, or 0 when it can't be read.
	 *
	 * Only px is honoured. A percentage or viewport unit resolves against a
	 * containing block we cannot see from markup, and guessing one produced the
	 * wrong winner more often than declining to.
	 */
	private static function style_area( string $style ): int {
		$w = self::style_px( $style, 'width' );
		$h = self::style_px( $style, 'height' );
		if ( $w > 0 && $h > 0 ) {
			return $w * $h;
		}
		if ( $w > 0 ) {
			return (int) round( $w * $w * self::ASSUMED_ASPECT_RATIO );
		}
		return 0;
	}

	/** One px-valued CSS length from an inline style, or 0. */
	private static function style_px( string $style, string $prop ): int {
		if ( preg_match( '#(?:^|;)\s*' . preg_quote( $prop, '#' ) . '\s*:\s*(\d+(?:\.\d+)?)px#i', $style, $m ) ) {
			return (int) round( (float) $m[1] );
		}
		return 0;
	}

	/**
	 * How likely is this <img> to be the LCP element? Higher wins.
	 *
	 * Rendered area is the best available proxy, and we can only read what the
	 * markup declares:
	 *
	 *   1. `width` × `height` attributes — the real area, when present.
	 *   2. The largest `srcset` / `data-srcset` candidate width, squared into a
	 *      pseudo-area. A responsive hero usually omits width/height but ships
	 *      a 1600w+ candidate, which says more about its size than its
	 *      position ever did.
	 *   3. Nothing readable → a neutral score, so the image still competes
	 *      (matching looks_too_small()'s "don't guess" rule) but loses to any
	 *      image we CAN measure as larger.
	 *
	 * @param string $tag    The full <img> tag.
	 * @param string $srcset Resolved srcset (may come from data-srcset).
	 */
	private static function lcp_score( string $tag, string $srcset ): float {
		$w = self::attr( $tag, 'width' );
		$h = self::attr( $tag, 'height' );
		if ( '' !== $w && '' !== $h && is_numeric( $w ) && is_numeric( $h ) ) {
			return (float) ( (int) $w * (int) $h );
		}

		$widest = self::widest_srcset_width( $srcset );
		if ( $widest > 0 ) {
			// Estimate an AREA, not a square. Squaring the width compared a
			// pseudo-area against a real one and overstated the width-only
			// candidate by roughly the inverse of its aspect ratio, so a
			// 1024w sidebar thumbnail (1 048 576) beat a declared 1200×600
			// hero (720 000) — a regression on exactly the mixed pages that
			// document order used to get right, since the hero usually comes
			// first. Assuming a 16:9 box keeps both sides in the same units.
			return round( $widest * $widest * self::ASSUMED_ASPECT_RATIO );
		}

		return (float) self::UNKNOWN_SIZE_SCORE;
	}

	/**
	 * Fold the author's own priority signals and document position into an
	 * area score. (FBS-84576)
	 *
	 * Boosts are ADDITIVE, in area units, so they can rescue an image whose
	 * size the markup doesn't declare: a hero with no width/height and no
	 * `w`-descriptor srcset scores UNKNOWN_SIZE_SCORE, and multiplying that
	 * by any factor still loses to a 548×136 logo that declares itself. This
	 * is exactly the live miss — the real hero carried loading="eager"
	 * fetchpriority="high" and lost to three dimension-declaring decoys.
	 *
	 *   - fetchpriority="high" is the strongest signal there is: the author
	 *     (or WP core's own LCP detection) has already named this image the
	 *     hero. Worth a hero-sized area.
	 *   - An EXPLICIT loading="eager" is a weaker but deliberate "load me
	 *     now" (the default is eager, so writing it out is a choice).
	 *
	 * Position is a light multiplicative weight — earlier is better, but the
	 * spread is capped well under 5× so it can only break near-ties, never
	 * outrank a genuinely larger image further down (the logo-vs-hero case).
	 *
	 * @param float  $score Base area score from lcp_score() / style_area().
	 * @param string $tag   The candidate's full tag (for the signal attrs).
	 * @param int    $order Document-order index of the candidate.
	 */
	private static function weighted_score( float $score, string $tag, int $order ): float {
		if ( 'high' === strtolower( self::attr( $tag, 'fetchpriority' ) ) ) {
			$score += self::FETCHPRIORITY_HIGH_BOOST;
		}
		if ( 'eager' === strtolower( self::attr( $tag, 'loading' ) ) ) {
			$score += self::EAGER_BOOST;
		}
		return $score * self::position_weight( $order );
	}

	/**
	 * Document-position weight: 1.25 for the first image, easing to 1.0 by
	 * the tenth. The whole spread is 25%, far under the 5× area difference it
	 * must never override — it exists only to keep the old first-wins
	 * behaviour for images we can't tell apart.
	 */
	private static function position_weight( int $order ): float {
		return 1.0 + 0.25 * max( 0.0, 1.0 - $order / 10 );
	}

	/**
	 * Area-unit boost for fetchpriority="high" — roughly a 940×530 hero, so
	 * an explicitly-marked image outranks any mid-page decoy even when its
	 * own size is unreadable, while a genuinely huge unmarked image can still
	 * beat a marked small one.
	 */
	private const FETCHPRIORITY_HIGH_BOOST = 500000.0;

	/**
	 * Area-unit boost for an explicit loading="eager" — roughly 420×240,
	 * enough to break ties in favour of the author's intent without letting
	 * an eager logo outrank a plain hero.
	 */
	private const EAGER_BOOST = 100000.0;

	/**
	 * Byte ranges of <footer>/<nav>/<aside> regions. Nesting-aware per tag
	 * name (a nav inside a nav extends the range); an unclosed open tag
	 * poisons through to the end of the document, which errs on the side of
	 * not preloading — the safe direction, since a wrong preload is worse
	 * than none. (FBS-84576)
	 *
	 * @return array<int,array{0:int,1:int}> [start, end] byte offsets.
	 */
	private static function chrome_container_ranges( string $html ): array {
		$ranges = array();
		foreach ( array( 'footer', 'nav', 'aside' ) as $name ) {
			// (?=[\s/>]) rather than \b: a word boundary sits before the `-`
			// of a custom element, so `<nav\b` would swallow `<nav-menu>`.
			if ( ! preg_match_all( '#<(/?)' . $name . '(?=[\s/>])[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			$depth = 0;
			$start = 0;
			foreach ( $m[0] as $i => $match ) {
				$closing = '' !== $m[1][ $i ][0];
				if ( ! $closing ) {
					if ( 0 === $depth ) {
						$start = $match[1];
					}
					++$depth;
				} elseif ( $depth > 0 ) {
					--$depth;
					if ( 0 === $depth ) {
						$ranges[] = array( $start, $match[1] );
					}
				}
			}
			if ( $depth > 0 ) {
				$ranges[] = array( $start, strlen( $html ) );
			}
		}
		return $ranges;
	}

	/** @var array{0:string,1:array<int,array{0:int,1:int}>}|null The last page's skip_ranges(). */
	private static $skip_memo = null;

	/**
	 * Chrome containers and markup hidden on arrival: the spans whose
	 * images and backgrounds never compete for the main image.
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	private static function skip_ranges( string $html ): array {
		if ( null === self::$skip_memo || self::$skip_memo[0] !== $html ) {
			self::$skip_memo = array( $html, array_merge( self::chrome_container_ranges( $html ), Lazy_Loader::hidden_ranges( $html ) ) );
		}
		return self::$skip_memo[1];
	}

	/**
	 * Does a tag contain any of the given substring patterns?
	 *
	 * @param string[] $patterns
	 */
	private static function matches_any( string $tag, array $patterns ): bool {
		foreach ( $patterns as $needle ) {
			if ( '' !== $needle && false !== stripos( $tag, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/** Does a byte offset fall inside any of the given [start, end] ranges? */
	private static function offset_in_ranges( int $offset, array $ranges ): bool {
		foreach ( $ranges as $range ) {
			// >= on the start: a closed <details> span from
			// Lazy_Loader::hidden_ranges() opens right at the first image
			// after its <summary>.
			if ( $offset >= $range[0] && $offset < $range[1] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The real tags with one of the given names, as [tag, offset].
	 *
	 * @param array<int,string> $real_at Real tags by offset.
	 * @param string            $names   Tag names, `|`-separated.
	 * @return array<int,array{0:string,1:int}>
	 */
	private static function real_elements( array $real_at, string $names ): array {
		$out = array();
		foreach ( $real_at as $offset => $tag ) {
			if ( preg_match( '#^<(?:' . $names . ')(?=[\s/>])#i', $tag ) ) {
				$out[] = array( $tag, $offset );
			}
		}
		return $out;
	}

	/** @return array<int,array{0:int,1:int}> Bounded deferred sections, using Turbo's parser. */
	private static function turbo_ranges( string $html ): array {
		$masked = Html_Spans::mask( $html );
		$ranges = array();
		foreach ( self::real_tags( $html, array() ) as $match ) {
			if ( ! array_key_exists( 'data-xspeed-turbo', self::tag_attrs( $match[0] ) ) ) {
				continue;
			}
			$end = Html_Spans::element_end( $masked, $match[1] );
			if ( null !== $end ) {
				$ranges[] = array( $match[1], $end );
			}
		}
		return $ranges;
	}

	/**
	 * Score for an image whose size we can't read at all.
	 *
	 * Deliberately non-zero: an unmeasurable image must still beat nothing and
	 * still be preloadable on a page where no image declares its size. But it
	 * sits below a 200×200 declared area (40 000), so anything we CAN measure
	 * as a plausible hero outranks a guess.
	 */
	private const UNKNOWN_SIZE_SCORE = 1;

	/**
	 * Height-to-width ratio assumed when only a `w` descriptor is readable.
	 *
	 * 9/16 — the commonest hero/banner shape, and close enough that a
	 * width-only candidate is compared against a declared w×h area on the
	 * same scale rather than being systematically inflated.
	 */
	private const ASSUMED_ASPECT_RATIO = 9 / 16;

	/**
	 * Largest `w` descriptor in a srcset, or 0 when there isn't one.
	 *
	 * Only `w` descriptors are read. An `x` descriptor (`hero.jpg 2x`)
	 * describes pixel density, not layout width, so it says nothing about
	 * rendered area.
	 */
	private static function widest_srcset_width( string $srcset ): int {
		if ( '' === $srcset ) {
			return 0;
		}
		$widest = 0;
		foreach ( explode( ',', $srcset ) as $candidate ) {
			if ( preg_match( '#(\d+)w\s*$#', trim( $candidate ), $m ) ) {
				$widest = max( $widest, (int) $m[1] );
			}
		}
		return $widest;
	}

	/**
	 * Assemble one <link rel="preload" as="image" fetchpriority="high">.
	 *
	 * The href/srcset run through the `xspeed_lcp_preload_url` /
	 * `xspeed_lcp_preload_srcset` filters first. This is the coordination point
	 * with format-negotiating layers (Pro's Images module wraps the LCP <img> in
	 * a <picture> with a WebP/AVIF <source>, so the browser paints e.g.
	 * hero.png.webp, NOT the hero.png this preload would otherwise point at —
	 * making the high-priority preload a wasted download while the real LCP
	 * resource goes un-preloaded). By filtering the URL, a webp/avif layer can
	 * redirect the preload to the format it will actually serve, WITHOUT Free
	 * knowing that layer exists. (FBS-83553 H3)
	 */
	private static function preload_link( string $src, string $srcset, string $sizes, string $kind = 'img', string $media = '' ): string {
		// Resolve the `type` from the ORIGINAL image URL (before rewriting), so a
		// negotiating layer can key off the source .jpg/.png — after rewriting,
		// the URL is already a .webp and the derivation would no-op.
		$original = $src;
		/**
		 * Filter an explicit `type` for the preload link (e.g. "image/webp").
		 * Empty = omit. A typed image preload is only fetched by browsers that
		 * accept that type, so pairing a webp href with type="image/webp" is safe
		 * even though the markup is baked into a shared cache file.
		 *
		 * @param string $type Defaults to '' (no type attribute).
		 * @param string $src  The ORIGINAL (pre-rewrite) preload URL.
		 * @param string $kind `img` for an <img>, `background` for a CSS
		 *                     background or a video poster. Only an <img> can be
		 *                     wrapped in <picture>; a background is requested by
		 *                     the URL its stylesheet names.
		 */
		$type = (string) apply_filters( 'xspeed_lcp_preload_type', '', $original, $kind );
		/**
		 * Filter the LCP preload href. Return a modern-format sibling (webp/avif)
		 * when one will actually be served for this image.
		 *
		 * @param string $src  The original image URL chosen for preload.
		 * @param string $kind `img` or `background`, as for xspeed_lcp_preload_type.
		 */
		$src = (string) apply_filters( 'xspeed_lcp_preload_url', $src, $kind );
		if ( '' !== $srcset ) {
			/**
			 * @param string $srcset The original srcset chosen for preload.
			 * @param string $kind   `img` or `background`.
			 */
			$srcset = (string) apply_filters( 'xspeed_lcp_preload_srcset', $srcset, $kind );
		}

		$attrs = sprintf( 'href="%s"', esc_url( $src ) );

		if ( '' !== $srcset ) {
			// Preserve the responsive candidate set so the browser preloads
			// the same file it would have chosen from the <img>.
			$attrs .= sprintf( ' imagesrcset="%s"', esc_attr( html_entity_decode( $srcset, ENT_QUOTES ) ) );
			// `sizes="auto"` (WordPress 6.7+) means the layout width, and
			// only on a lazy <img>; `imagesizes` has no such value. A link
			// reads the rest of the list, as an <img> that is not lazy does.
			$sizes = self::without_auto_sizes( html_entity_decode( $sizes, ENT_QUOTES ) );
			if ( '' !== $sizes ) {
				$attrs .= sprintf( ' imagesizes="%s"', esc_attr( $sizes ) );
			}
		}

		if ( '' !== $type ) {
			$attrs .= sprintf( ' type="%s"', esc_attr( $type ) );
		}

		if ( '' !== $media ) {
			$attrs .= sprintf( ' media="%s"', esc_attr( $media ) );
		}

		return sprintf( '<link rel="preload" as="image" %s fetchpriority="high">' . "\n", $attrs );
	}

	/**
	 * Extract a single/double-quoted attribute value from a tag. Returns ''
	 * when the attribute is absent.
	 */
	private static function attr( string $tag, string $name ): string {
		// Anchor on a real attribute boundary, not `\b`. A word boundary sits
		// between the `-` and the `w` of `data-width`, so `\bwidth=` matched
		// inside it: a lazy-loaded hero carrying `data-width="50"
		// data-height="50"` was scored 50×50 and rejected by
		// looks_too_small() — defeating the feature on exactly the images the
		// data-src/data-srcset handling exists to support. Requiring
		// whitespace (or the start of the string) before the name means only
		// a genuine attribute matches.
		if ( self::$bounded ) {
			return trim( (string) self::attribute( $tag, $name ) );
		}
		if ( preg_match( '#(?:^|\s)' . preg_quote( $name, '#' ) . '\s*=\s*(["\'])(.*?)\1#is', $tag, $m ) ) {
			return trim( $m[2] );
		}
		return '';
	}

	/**
	 * Each attribute of a tag, in order, read as scan_attributes() reads it.
	 *
	 * @return array<int,array{0:string,1:string,2:int,3:int,4:int,5:int}>
	 */
	private static function attribute_spans( string $tag ): array {
		$name_end = 1 + strspn( $tag, '/', 1 );
		$name_end += strcspn( $tag, " \t\n\f\r/>", $name_end );
		return self::scan_attributes( $tag, $name_end )[0];
	}

	/**
	 * Whether the tag's own `src` attribute (the first one, as the browser
	 * reads it) has a quoted value. Text inside another attribute's value
	 * does not count.
	 */
	private static function src_is_quoted( string $tag ): bool {
		foreach ( self::attribute_spans( $tag ) as [ $name, , , , , $raw ] ) {
			if ( 'src' === $name ) {
				return $raw >= 0 && isset( $tag[ $raw ] ) && ( '"' === $tag[ $raw ] || "'" === $tag[ $raw ] );
			}
		}
		return false;
	}

	/**
	 * Read a tag's attributes from the end of its name, as the HTML tokenizer
	 * does. Whitespace and a stray `/` separate attributes, and so does the
	 * end of a quoted value: in `id="a"data-tpl='<img src="b">'` the second
	 * attribute is `data-tpl`, and the markup in it is its value. Quoted and
	 * unquoted values are always consumed whole.
	 *
	 * Each attribute is [lowercase name, value without quotes, offset of the
	 * name, offset past the value, offset past the previous attribute or the
	 * tag name, offset of the raw value or -1 when there is no `=`].
	 *
	 * @return array{0:array<int,array{0:string,1:string,2:int,3:int,4:int,5:int}>,1:int|null} Attributes and the offset of the closing `>`, null when the tag never ends.
	 */
	private static function scan_attributes( string $s, int $i ): array {
		$ws   = " \t\n\f\r";
		$len  = strlen( $s );
		$out  = array();
		$prev = $i;
		while ( true ) {
			$i += strspn( $s, $ws . '/', $i );
			if ( $i >= $len ) {
				return array( $out, null );
			}
			if ( '>' === $s[ $i ] ) {
				return array( $out, $i );
			}
			// A name runs to whitespace, `/`, `>` or `=`; a leading `=` is
			// part of it.
			$at    = $i;
			$i    += 1 + strcspn( $s, $ws . '/>=', $i + 1 );
			$name  = strtolower( substr( $s, $at, $i - $at ) );
			$value = '';
			$raw   = -1;
			$j     = $i + strspn( $s, $ws, $i );
			if ( $j < $len && '=' === $s[ $j ] ) {
				$j  += 1 + strspn( $s, $ws, $j + 1 );
				$raw = $j;
				if ( $j < $len && ( '"' === $s[ $j ] || "'" === $s[ $j ] ) ) {
					$close = strpos( $s, $s[ $j ], $j + 1 );
					if ( false === $close ) {
						return array( $out, null );
					}
					$value = substr( $s, $j + 1, $close - $j - 1 );
					$i     = $close + 1;
				} else {
					$n     = strcspn( $s, $ws . '>', $j );
					$value = substr( $s, $j, $n );
					$i     = $j + $n;
				}
			}
			$out[] = array( $name, $value, $at, $i, $prev, $raw );
			$prev  = $i;
		}
	}

	/** The first value of an attribute, read by boundaries; null when the tag has none. */
	private static function attribute( string $tag, string $name ): ?string {
		$name = strtolower( $name );
		foreach ( self::attribute_spans( $tag ) as [ $key, $value ] ) {
			if ( $key === $name ) {
				return $value;
			}
		}
		return null;
	}

	/**
	 * Remove an attribute by its boundaries. With $value, only one holding
	 * that value (case-insensitive) goes. $limit -1 removes every match.
	 */
	private static function remove_attribute( string $tag, string $name, string $value = '', int $limit = 1 ): string {
		// Each cut runs from the end of the previous attribute, so its
		// separator goes too. Neighbouring cuts merge into one. $before is
		// what the cut follows: the tag name or a bare name, an unquoted
		// value, or a quoted one.
		$cuts   = array();
		$found  = 0;
		$before = 'name';
		foreach ( self::attribute_spans( $tag ) as [ $key, $held, , $end, $prev, $raw ] ) {
			$kind = $raw < 0 ? 'name' : ( $raw < $end && ( '"' === $tag[ $raw ] || "'" === $tag[ $raw ] ) ? 'quoted' : 'unquoted' );
			if ( $found === $limit || $key !== $name || ( '' !== $value && strtolower( trim( $held ) ) !== $value ) ) {
				$before = $kind;
				continue;
			}
			++$found;
			$last = count( $cuts ) - 1;
			if ( $last >= 0 && $cuts[ $last ][1] === $prev ) {
				$cuts[ $last ][1] = $end;
			} else {
				$cuts[] = array( $prev, $end, $before );
			}
		}
		$edits = array();
		foreach ( $cuts as [ $from, $end, $after ] ) {
			$edits[] = array( $from, $end - $from, self::separator( $after, $tag, $end ) );
		}
		return self::apply_edits( $tag, $edits );
	}

	/**
	 * What must stay between two parts of a tag once the attributes between
	 * them are cut, so the browser reads both parts as it did before.
	 *
	 * An unquoted value runs on through `/` and any name (`src=/a.jpg/`), so
	 * it needs a space before anything but `>`. After a bare name, `=` would
	 * give that name a value, even with whitespace before it, so a `=` that
	 * starts the next name gets ` /`. A name joined to what came before gets
	 * a space.
	 *
	 * @param string $after 'name', 'unquoted' or 'quoted': what the cut follows.
	 * @param string $tag   The whole tag.
	 * @param int    $at    Where the kept text starts again after the cut.
	 */
	private static function separator( string $after, string $tag, int $at ): string {
		$next = $tag[ $at ] ?? '';
		if ( 'name' === $after && '' !== $next && false !== strpos( " \t\n\f\r", $next ) ) {
			$skip = $at + strspn( $tag, " \t\n\f\r", $at );
			return '=' === ( $tag[ $skip ] ?? '' ) ? ' /' : '';
		}
		if ( '' === $next || false !== strpos( " \t\n\f\r>", $next ) ) {
			return '';
		}
		if ( '/' === $next ) {
			return 'unquoted' === $after ? ' ' : '';
		}
		if ( '=' === $next ) {
			return 'name' === $after ? ' /' : ( 'unquoted' === $after ? ' ' : '' );
		}
		return ' ';
	}

	/** Whether an <img> or <video> tag hides itself, by `hidden` or an inline display:none. */
	private static function tag_hidden( string $tag, string $name ): bool {
		if ( ! self::$bounded ) {
			return Lazy_Loader::tag_is_hidden( $tag, $name );
		}
		return null !== self::attribute( $tag, 'hidden' )
			|| (bool) preg_match( '#(?<![-\w])display\s*:\s*none#i', (string) self::attribute( $tag, 'style' ) );
	}

	/** Lazy_Loader::is_background_video_without_poster(), reading attributes by boundaries when measured. */
	private static function background_video_without_poster( string $tag ): bool {
		if ( ! self::$bounded ) {
			return Lazy_Loader::is_background_video_without_poster( $tag );
		}
		$has = static fn( string $name ): bool => null !== self::attribute( $tag, $name );
		return ( $has( 'autoplay' ) || $has( 'data-xspeed-autoplay' ) ) && $has( 'muted' ) && $has( 'loop' ) && ! $has( 'controls' )
			&& '' === trim( (string) self::attribute( $tag, 'poster' ) );
	}

	/**
	 * Resolve the URL/srcset/sizes the browser will actually paint for an
	 * <img>, seeing through JS-lazy placeholders. When `src` is a data: URI (a
	 * builder/lazy-loader placeholder), fall back to `data-src`; likewise carry
	 * `data-srcset`/`data-sizes` when the plain ones are absent. Returns
	 * ['', '', ''] when there's no real raster URL to preload. (FBS-83553 H1)
	 *
	 * @return array{0:string,1:string,2:string} [src, srcset, sizes]
	 */
	private static function effective_image_src( string $tag ): array {
		$src = self::attr( $tag, 'src' );
		if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
			$data_src = self::attr( $tag, 'data-src' );
			if ( '' !== $data_src && 0 !== stripos( $data_src, 'data:' ) ) {
				$src = $data_src;
			}
		}
		if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
			return array( '', '', '' );
		}
		$srcset = self::attr( $tag, 'srcset' );
		if ( '' === $srcset ) {
			$srcset = self::attr( $tag, 'data-srcset' );
		}
		$sizes = self::attr( $tag, 'sizes' );
		if ( '' === $sizes ) {
			$sizes = self::attr( $tag, 'data-sizes' );
		}
		return array( $src, $srcset, $sizes );
	}

	/**
	 * At/below this (px) in BOTH width and height, an image is treated as a
	 * logo/icon/avatar rather than an LCP hero. 200px clears real content heroes
	 * (which are typically ≥ 400px wide) while catching site logos and avatars
	 * — including the 150×150 logo the picker used to mistakenly preload.
	 */
	private const MIN_LCP_DIMENSION = 200;

	/**
	 * Class/role/filename markers that identify site chrome (logo, icon,
	 * avatar, spinner, emoji) which should never be treated as the LCP hero,
	 * regardless of declared size.
	 */
	private const NON_HERO_MARKERS = array( 'logo', 'icon', 'avatar', 'gravatar', 'spinner', 'emoji', 'site-icon', 'custom-logo' );

	/**
	 * Below this declared area (px²) an image is a badge/thumb/divider, never
	 * an LCP hero — 10 000 is a 100×100 square, or a 500×20 strip. Applied
	 * only when BOTH dimensions are readable. (FBS-84576)
	 */
	private const MIN_LCP_AREA = 10000;

	/**
	 * Is this <img> too small / too chrome-like to be the LCP hero? True when
	 * either (a) it carries a logo/icon/avatar marker, (b) an explicit
	 * `data-no-lcp` opt-out, or (c) BOTH width and height are present and
	 * both are ≤ the dimension threshold, or their area is under
	 * MIN_LCP_AREA. Missing dimensions are NOT guessed — an image whose size
	 * we can't read still competes. (FBS-83553 H1 "logo before hero".)
	 */
	private static function looks_too_small( string $tag ): bool {
		if ( self::$bounded ? null !== self::attribute( $tag, 'data-no-lcp' ) : false !== stripos( $tag, 'data-no-lcp' ) ) {
			return true;
		}
		// Marker check against class / id / src (covers "custom-logo", a
		// "…/logo.png" filename, role="img" avatars, etc.).
		$haystack = strtolower( self::attr( $tag, 'class' ) . ' ' . self::attr( $tag, 'id' ) . ' ' . self::attr( $tag, 'src' ) );
		foreach ( self::NON_HERO_MARKERS as $marker ) {
			if ( false !== strpos( $haystack, $marker ) ) {
				return true;
			}
		}
		$w = self::attr( $tag, 'width' );
		$h = self::attr( $tag, 'height' );
		if ( '' === $w || '' === $h || ! is_numeric( $w ) || ! is_numeric( $h ) ) {
			return false; // unknown size — don't guess; let it compete.
		}
		if ( (int) $w * (int) $h < self::MIN_LCP_AREA ) {
			return true;
		}
		return (int) $w <= self::MIN_LCP_DIMENSION && (int) $h <= self::MIN_LCP_DIMENSION;
	}

	/** Most candidates one answer may carry (one per device class). */
	private const MAX_SUPPLIED_CANDIDATES = 3;

	/**
	 * The filter's answer as a list of well-formed candidates, or null when
	 * it is no answer or not one this understands (then the automatic pick
	 * runs). An empty list means "this page has no LCP image".
	 *
	 * @param mixed $answer What `xspeed_lcp_preload_candidate` returned.
	 * @return array<int,array{url:string,srcset:string,sizes:string,kind:string,media:string}>|null
	 */
	private static function supplied_candidates( $answer ): ?array {
		if ( ! is_array( $answer ) || empty( $answer ) ) {
			return null;
		}
		$items = array_key_exists( 'url', $answer ) ? array( $answer ) : $answer;
		if ( array_values( $items ) !== $items || count( $items ) > self::MAX_SUPPLIED_CANDIDATES ) {
			return null;
		}
		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! array_key_exists( 'url', $item ) || ! is_string( $item['url'] ) ) {
				return null;
			}
			$url = trim( $item['url'] );
			if ( '' === $url ) {
				// "No LCP image" only makes sense as the whole answer.
				if ( 1 === count( $items ) ) {
					return array();
				}
				return null;
			}
			// Absolute, protocol-relative or root-relative. A bare `hero.png`
			// passed esc_url() as `http://hero.png`: a high-priority fetch to
			// a host that does not exist.
			if ( '' === esc_url( $url ) || ! preg_match( '#^(?:https?:)?/#i', $url ) ) {
				return null;
			}
			// A media rule this cannot use rejects the answer. Dropping only
			// the rule kept the preload and sent it to every device.
			$media = $item['media'] ?? '';
			if ( ! is_string( $media ) || strlen( $media ) > 200 || preg_match( '#[<>"]#', $media ) ) {
				return null;
			}
			$text  = static fn ( $v, int $max ): string => ( is_string( $v ) && strlen( $v ) <= $max ) ? trim( $v ) : '';
			$out[] = array(
				'url'    => $url,
				'srcset' => $text( $item['srcset'] ?? '', 4096 ),
				'sizes'  => $text( $item['sizes'] ?? '', 512 ),
				'kind'   => 'background' === ( $item['kind'] ?? '' ) ? 'background' : 'img',
				'media'  => trim( $media ),
				'require_img_match' => true === ( $item['require_img_match'] ?? false ),
			);
		}
		return $out;
	}

	/**
	 * Preload what an extension supplied, and promote the <img> it names.
	 *
	 * The answer is measured, not guessed, so every other <img> gives up a
	 * stray `fetchpriority="high"`: two High images compete with the one
	 * that paints first.
	 *
	 * @param string                                                                           $html       Page HTML.
	 * @param array<int,array{url:string,srcset:string,sizes:string,kind:string,media:string}> $candidates From supplied_candidates().
	 * @param bool                                                                             $real       Count only real tags, as the measured pass does.
	 * @return array{0:string,1:string} [rewritten html, preload markup]
	 */
	private static function build_supplied_preload( string $html, array $candidates, bool $real = false ): array {
		// Scoped when any preload carries a media rule, even a single one:
		// Pro sends one desktop-only candidate when the phone's LCP is text,
		// and promoting that <img> made phones download a hero they hide.
		$scoped = '' !== implode( '', array_column( $candidates, 'media' ) );
		$skip   = array_merge( self::chrome_container_ranges( $html ), Lazy_Loader::hidden_ranges( $html ) );

		// Which <img> index each candidate promotes: the first one, outside
		// site chrome and hidden markup, whose src or one of whose srcset
		// URLs IS the candidate. A substring match picked an earlier image
		// whose srcset merely contained the name.
		// Two candidates may claim the same <img>: a phone and a desktop size
		// of one responsive image. The second one is still an <img>, not a
		// background.
		$promote = array();
		$matched = array();
		$images  = self::image_tags( $html, $real );
		if ( ! empty( $images ) ) {
			foreach ( $candidates as $c => $candidate ) {
				foreach ( $images as $index => $match ) {
					[ $tag, $offset ] = $match;
					if ( self::offset_in_ranges( $offset, $skip ) || self::tag_hidden( $tag, 'img' ) ) {
						continue;
					}
					[ $src, $img_srcset, $img_sizes ] = self::effective_image_src( $tag );
					if ( ! self::same_url( $src, $candidate['url'] ) && ! self::srcset_has( $img_srcset, $candidate['url'] ) ) {
						continue;
					}
					$promote[ $index ] = true;
					$matched[ $c ]     = $index;
					// The <img> may already be served as a format sibling the
					// answer did not name (`hero.png.webp` for `hero.png`: an
					// image plugin swapped it for this browser). Preload what
					// the <img> will fetch, or the page downloads both.
					if ( self::format_original( $src ) !== $src ) {
						$candidates[ $c ]['url']    = html_entity_decode( $src, ENT_QUOTES );
						$candidates[ $c ]['srcset'] = html_entity_decode( $img_srcset, ENT_QUOTES );
						$candidates[ $c ]['sizes']  = $img_sizes;
					}
					// An answer that names only the URL still gets the <img>'s
					// responsive set: without it the preload fetches the full
					// file and the browser then downloads the size it shows.
					if ( '' === $candidates[ $c ]['srcset'] && '' !== $img_srcset ) {
						$candidates[ $c ]['srcset'] = $img_srcset;
						$candidates[ $c ]['sizes']  = $img_sizes;
					}
					break;
				}
			}
		}

		// A scoped <img> stays lazy, and with `sizes="auto"` alone it picks
		// its file from its layout width, which no preload knows. Its
		// candidate is dropped before anything changes: no preload, no
		// `high`, and with nothing left, no other <img> loses its `high`.
		$dropped   = array();
		$untouched = array();
		if ( $scoped ) {
			foreach ( $matched as $c => $index ) {
				if ( self::auto_sizes_unprovable( $candidates[ $c ]['srcset'], $candidates[ $c ]['sizes'] ) ) {
					$dropped[ $c ] = true;
				}
			}
			foreach ( array_keys( $promote ) as $index ) {
				if ( array() === array_diff( array_keys( $matched, $index, true ), array_keys( $dropped ) ) ) {
					unset( $promote[ $index ] );
					$untouched[ $index ] = true;
				}
			}
			if ( count( $dropped ) === count( $candidates ) ) {
				return array( $html, '' );
			}
		}

		$seen    = -1;
		$rewrite = static function ( array $m ) use ( &$seen, $promote, $scoped, $untouched ) {
			++$seen;
			if ( isset( $untouched[ $seen ] ) ) {
				return $m[0];
			}
			if ( isset( $promote[ $seen ] ) ) {
				// Scoped to a device: make the <img> lazy, so the device
				// that hides it never downloads it. Keeping whatever
				// `loading` it had was not enough: Lazy Load's default
				// "load the first image straight away" had already made
				// it eager. The device that shows it gets it from its own
				// preload, which already fetched it early.
				return $scoped ? self::without_auto_sizes_attr( self::force_lazy( self::set_fetchpriority( $m[0] ) ) ) : self::promote_lcp_img( $m[0] );
			}
			return self::without_high( $m[0] );
		};
		$html = $real ? self::rewrite_tags( $html, $images, $rewrite ) : (string) preg_replace_callback( '#<img\b[^>]*>#i', $rewrite, $html );

		$preload = '';
		foreach ( $candidates as $c => $candidate ) {
			// An image the page shows through no <img> is a background,
			// whatever the answer said: nothing here can wrap it in <picture>.
			$kind     = isset( $matched[ $c ] ) ? $candidate['kind'] : 'background';
			if ( isset( $dropped[ $c ] ) ) {
				continue;
			}
			$intent = self::preload_link( $candidate['url'], $candidate['srcset'], $candidate['sizes'], $kind, $candidate['media'] );
			if ( ! self::preload_covered( $html . $preload, $intent ) ) {
				$preload .= $intent;
			}
		}
		return array( $html, $preload );
	}

	/**
	 * The preload candidates for a main image chosen for this page or by a
	 * site-wide rule (#703).
	 *
	 * The choice arrives from the module already resolved:
	 *  - `none`     (bool) the page has no main image;
	 *  - `urls`     (string[]) the image, by URL; an attachment's other sizes
	 *               are listed too, since a theme prints whichever it likes;
	 *  - `pattern`  (string) text an <img> tag contains, as in the exclusion
	 *               list, for a rule that names a file name or class;
	 *  - `link_url` (string) a URL to preload as given when no <img> on the
	 *               page shows the image: a hero painted from CSS.
	 *
	 * The first visible <img> outside site chrome that shows the image wins,
	 * and the preload carries its own srcset and sizes. Null when the choice
	 * cannot be applied to this page, so the automatic pick runs instead.
	 *
	 * @param mixed  $choice What the module resolved.
	 * @param bool   $real   Count only real tags, as the measured pass does.
	 * @return array<int,array{url:string,srcset:string,sizes:string,kind:string,media:string}>|null
	 */
	private static function chosen_candidates( string $html, $choice, bool $real = false ): ?array {
		if ( ! is_array( $choice ) ) {
			return null;
		}
		if ( ! empty( $choice['none'] ) ) {
			return array();
		}
		$urls    = array_values( array_filter( array_map( 'strval', (array) ( $choice['urls'] ?? array() ) ) ) );
		$pattern = trim( (string) ( $choice['pattern'] ?? '' ) );
		$skip    = array_merge( self::chrome_container_ranges( $html ), Lazy_Loader::hidden_ranges( $html ) );

		if ( ! empty( $urls ) || '' !== $pattern ) {
			// A rule naming `fold.jpg` matched a script template of that
			// image first, which then took the eager loading and `high`. (#822)
			foreach ( self::image_tags( $html, $real ) as $match ) {
				[ $tag, $offset ] = $match;
				if ( self::offset_in_ranges( $offset, $skip ) || self::tag_hidden( $tag, 'img' ) ) {
					continue;
				}
				[ $src, $srcset, $sizes ] = self::effective_image_src( $tag );
				if ( '' === $src ) {
					continue;
				}
				$hit = '' !== $pattern && false !== stripos( $tag, $pattern );
				foreach ( $urls as $url ) {
					if ( $hit ) {
						break;
					}
					$hit = self::same_url( $src, $url ) || self::srcset_has( $srcset, $url );
				}
				if ( ! $hit ) {
					continue;
				}
				$src = html_entity_decode( $src, ENT_QUOTES );
				// A document-relative src cannot be turned into a link without
				// guessing the base, so leave this page to the automatic pick.
				if ( ! preg_match( '#^(?:https?:)?/#i', $src ) ) {
					return null;
				}
				return array(
					array(
						'url'    => $src,
						'srcset' => html_entity_decode( $srcset, ENT_QUOTES ),
						'sizes'  => $sizes,
						'kind'   => 'img',
						'media'  => '',
					),
				);
			}
		}

		$link = trim( (string) ( $choice['link_url'] ?? '' ) );
		if ( '' !== $link && preg_match( '#^(?:https?:)?/#i', $link ) && '' !== esc_url( $link ) ) {
			return array(
				array(
					'url'    => $link,
					'srcset' => '',
					'sizes'  => '',
					'kind'   => 'background',
					'media'  => '',
				),
			);
		}
		return null;
	}

	/**
	 * Preload a chosen main image and make its <img> the page's one `high`
	 * image (#703). The supplied-candidate path already promotes the <img>
	 * and takes `high` from every other image; a choice also sets
	 * `loading="eager"`, so a lazy loader that runs later leaves it alone.
	 *
	 * @param array<int,array{url:string,srcset:string,sizes:string,kind:string,media:string}> $candidates
	 * @param bool                                                                             $real       Count only real tags, as the measured pass does.
	 * @return array{0:string,1:string} [rewritten html, preload markup]
	 */
	private static function build_chosen_preload( string $html, array $candidates, bool $real = false ): array {
		[ $html, $preload ] = self::build_supplied_preload( $html, $candidates, $real );
		if ( empty( $candidates ) ) {
			return array( $html, $preload );
		}
		$eager = static function ( array $m ): string {
			if ( 'high' !== strtolower( self::attr( $m[0], 'fetchpriority' ) ) ) {
				return $m[0];
			}
			$tag = self::without_loading( $m[0] );
			return (string) preg_replace( '#<img\b#i', '<img loading="eager"', $tag, 1 );
		};
		$html = $real ? self::rewrite_tags( $html, self::image_tags( $html, true ), $eager ) : (string) preg_replace_callback( '#<img\b[^>]*>#i', $eager, $html );
		return array( $html, $preload );
	}

	/** Set `loading="lazy"` on an <img>, replacing any other loading value. */
	private static function force_lazy( string $tag ): string {
		$tag = self::without_loading( $tag );
		return (string) preg_replace( '#<img\b#i', '<img loading="lazy"', $tag, 1 );
	}

	/** An <img> tag without its first `loading` attribute. */
	private static function without_loading( string $tag ): string {
		if ( self::$bounded ) {
			return self::remove_attribute( $tag, 'loading' );
		}
		return (string) preg_replace( '#\s*(?<![-\w])loading\s*=\s*(["\']?)[a-z]*\1#i', '', $tag, 1 );
	}

	/** Match image identity through the active CDN mapping and format siblings. */
	private static function same_url( string $a, string $b ): bool {
		return Cdn_Rewriter::same_asset( $a, $b, self::$cdn_context );
	}

	/**
	 * The measured main image of the page copy being built, or '' when there
	 * is none or the answer is not understood.
	 *
	 * @param string $page_url The page being served.
	 * @param string $device   The cache copy: 'mobile', 'tablet' or 'desktop' while the page cache keeps one per device, else ''.
	 */
	private static function measured_lcp_url( string $page_url, string $device ): string {
		/**
		 * The image a browser measured as the main (LCP) image of this page.
		 *
		 * `$device` names the cache copy being built while the page cache
		 * keeps a copy per device. It is '' while one copy serves every
		 * device: answer then only when every device measured the same
		 * image, because phones and desktops get this one page.
		 *
		 * @param array{lcp:string}|null $hints    Null leaves the page alone.
		 * @param string                 $page_url The page being served.
		 * @param string                 $device   'mobile', 'tablet', 'desktop' or ''.
		 */
		$answer = apply_filters( 'xspeed_measured_image_hints', null, $page_url, $device );
		$url    = is_array( $answer ) ? ( $answer['lcp'] ?? null ) : null;
		if ( ! is_string( $url ) || strlen( $url ) > 2048 || preg_match( '/[\s<>"\']/', $url )
			|| ! preg_match( '#^https?://#i', $url ) || ! is_array( $parts = wp_parse_url( $url ) ) || empty( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Which supplied candidate the measured main image agrees with: -1 for
	 * no supplied answer, the index of an <img> candidate that names the
	 * same image, or null when they disagree. An answer of "no main image",
	 * or one naming another image, disagrees.
	 *
	 * A media-scoped answer on a page that one copy serves to every device
	 * disagrees too. The measured image would load straight away on every
	 * device, while the answer keeps it to one.
	 *
	 * @param array<int,array<string,mixed>>|null $supplied From supplied_candidates().
	 * @param string                              $device   The cache copy, '' for one copy for every device.
	 */
	private static function measured_agreement( string $url, ?array $supplied, string $device ): ?int {
		if ( null === $supplied ) {
			return -1;
		}
		if ( '' === $device && '' !== implode( '', array_column( $supplied, 'media' ) ) ) {
			return null;
		}
		foreach ( $supplied as $at => $candidate ) {
			if ( 'img' === $candidate['kind'] && ( self::same_url( $candidate['url'], $url ) || self::srcset_has( $candidate['srcset'], $url ) ) ) {
				return $at;
			}
		}
		return null;
	}

	/**
	 * Preload each candidate's current <img> after checking that it fetches
	 * the candidate's URL.
	 *
	 * Each candidate is checked on its own. It needs exactly one visible
	 * <img>, outside site chrome, <picture> and deferred sections, whose
	 * src or srcset fetches the URL (through the CDN mapping, or as its
	 * `.webp`/`.avif` sibling). The preload carries that tag's own src,
	 * srcset and sizes and the candidate's `media`, so a page changed since
	 * it was measured never gets a hint for a file it no longer shows. A
	 * candidate with no match, a second match, or a format filter that
	 * changes the request in a way hint_fetches() cannot prove is dropped;
	 * the others still apply. So is a scoped one that stays lazy with
	 * `sizes="auto"` alone, before it changes anything.
	 *
	 * What each matched <img> gets depends on the candidate's `action`:
	 *  - `promote` (the default without `media`): loses `loading="lazy"`
	 *    and gets `fetchpriority="high"`;
	 *  - `scoped` (the default with `media`): gets `fetchpriority="high"`
	 *    and is made lazy where the Lazy module allows it, so the device
	 *    that hides it does not download it;
	 *  - `lazy`: no preload; made lazy where the Lazy module allows it.
	 * Every other <img> keeps its `loading` and gives up only a competing
	 * `fetchpriority="high"`. With no preload left, the page is returned
	 * unchanged.
	 *
	 * @param array<int,array{url:string,kind:string,media:string,action?:string}> $candidates The images to find.
	 * @param string[]                                                              $exclusions Image preload exclusions.
	 * @return array{0:string,1:string,2?:bool} [html, preload markup, true when matched]
	 */
	private static function build_matched_preload( string $html, array $candidates, array $exclusions ): array {
		// Read and edit as the browser parses, whatever the setting.
		$bounded       = self::$bounded;
		self::$bounded = true;
		try {
			$skip   = array_merge( self::chrome_container_ranges( $html ), Lazy_Loader::hidden_ranges( $html ), self::turbo_ranges( $html ) );
			$masked = Html_Spans::mask( $html );
			foreach ( self::real_tags( $html, array( 'picture' ) ) as [ , $offset ] ) {
				$skip[] = array( $offset, Html_Spans::element_end( $masked, $offset ) ?? strlen( $html ) );
			}
			$images = self::real_tags( $html, array( 'img' ) );

			$rank    = array( 'lazy' => 1, 'scoped' => 2, 'promote' => 3 );
			$actions = array();
			$skipped = array();
			$preload = '';
			foreach ( $candidates as $candidate ) {
				$action = $candidate['action'] ?? ( '' === $candidate['media'] ? 'promote' : 'scoped' );
				$match  = 'img' === $candidate['kind'] && isset( $rank[ $action ] ) ? self::live_image( $images, $candidate['url'], $skip, $exclusions ) : null;
				if ( null === $match ) {
					continue;
				}
				[ $index, $src, $srcset, $sizes, $src_key, $set ] = $match;
				if ( 'lazy' !== $action ) {
					// A lazy <img> sized by `sizes="auto"` alone picks its file
					// from its layout width, which a preload cannot know. It
					// is left as it is, with no preload and no `high`.
					$lazy = 'scoped' === $action && 'lazy' === strtolower( self::attr( self::lazy_if_allowed( $images[ $index ][0] ), 'loading' ) );
					if ( $lazy && self::auto_sizes_unprovable( $srcset, $sizes ) ) {
						$skipped[ $index ] = true;
						continue;
					}
					$intent = self::preload_link( $src, $srcset, $sizes, 'img', $candidate['media'] );
					if ( ! self::hint_fetches( self::tag_attrs( $intent ), $src_key, $set, self::src_is_quoted( $images[ $index ][0] ) ) ) {
						continue;
					}
					if ( ! self::preload_covered( $html . $preload, $intent ) ) {
						$preload .= $intent;
					}
				}
				if ( $rank[ $action ] > ( isset( $actions[ $index ] ) ? $rank[ $actions[ $index ] ] : 0 ) ) {
					$actions[ $index ] = $action;
				}
			}
			if ( ! in_array( 'promote', $actions, true ) && ! in_array( 'scoped', $actions, true ) ) {
				return array( $html, '' );
			}

			$edits = array();
			foreach ( $images as $index => [ $tag, $offset ] ) {
				switch ( $actions[ $index ] ?? '' ) {
					case 'promote':
						$new = self::promote_lcp_img( $tag );
						break;
					case 'scoped':
						$new = self::without_auto_sizes_attr( self::set_fetchpriority( self::lazy_if_allowed( $tag ) ) );
						break;
					case 'lazy':
						$new = self::lazy_if_allowed( self::without_high( $tag ) );
						break;
					default:
						// A skipped scoped image keeps every attribute.
						$new = isset( $skipped[ $index ] ) ? $tag : self::without_high( $tag );
				}
				if ( $new !== $tag ) {
					$edits[] = array( $offset, strlen( $tag ), $new );
				}
			}
			return array( self::apply_edits( $html, $edits ), $preload, true );
		} finally {
			self::$bounded = $bounded;
		}
	}

	/**
	 * The one visible <img> that fetches $url, or null when none or more
	 * than one does, or when it cannot be preloaded as it is: inside skipped
	 * markup, excluded from preloading, or carrying a lazy loader's
	 * placeholder or a request attribute the preload cannot copy.
	 *
	 * The <img> fetches $url when its src or a srcset URL is $url after the
	 * CDN mapping, or is its `.webp`/`.avif` sibling (`hero.jpg.webp` for
	 * `hero.jpg`), the one format mapping this can prove.
	 *
	 * @param array<int,array{0:string,1:int}> $images     From real_tags().
	 * @param array<int,array{0:int,1:int}>    $skip       Ranges no main image can sit in.
	 * @param string[]                         $exclusions Image preload exclusions.
	 * @return array{0:int,1:string,2:string,3:string,4:string,5:string[]}|null [index, src, srcset, sizes, src key, fetch set]
	 */
	private static function live_image( array $images, string $url, array $skip, array $exclusions ): ?array {
		$key = Cdn_Rewriter::asset_key( $url, self::$cdn_context );
		if ( null === $key ) {
			return null;
		}
		$key   = self::format_original( $key );
		$match = null;
		foreach ( $images as $index => [ $tag, $offset ] ) {
			if ( self::offset_in_ranges( $offset, $skip ) || self::tag_hidden( $tag, 'img' ) ) {
				continue;
			}
			$attrs   = self::tag_attrs( $tag );
			$src     = html_entity_decode( $attrs['src'] ?? '', ENT_QUOTES );
			$src_key = Cdn_Rewriter::asset_key( $src, self::$cdn_context );
			$set     = self::fetch_set( $attrs['srcset'] ?? '' );
			$urls    = array_map( static fn ( string $entry ): string => self::format_original( explode( "\n", $entry, 2 )[0] ), $set ?? array() );
			if ( $key !== self::format_original( (string) $src_key ) && ! in_array( $key, $urls, true ) ) {
				continue;
			}
			// A lazy loader's placeholder, or a request attribute the
			// preload cannot copy, means the <img> fetches something
			// else, or fetches it a second time.
			$unsupported = array( 'crossorigin', 'referrerpolicy', 'data-src', 'data-srcset', 'data-lazy-src', 'data-lazy-srcset', 'data-no-optimize' );
			if ( null !== $match || null === $src_key || null === $set || self::matches_any( $tag, $exclusions )
				|| array_intersect_key( $attrs, array_flip( $unsupported ) ) ) {
				return null;
			}
			$match = array( $index, $src, $attrs['srcset'] ?? '', $attrs['sizes'] ?? '', $src_key, $set );
		}
		return $match;
	}

	/**
	 * Whether a preload, after the `xspeed_lcp_preload_*` filters, fetches
	 * what the matched <img> will fetch.
	 *
	 * Unfiltered, it must name the <img>'s own src and srcset. A filter may
	 * point it at the `.webp` or `.avif` sibling with the matching `type`
	 * (`hero.jpg` to `hero.jpg.webp`, `image/webp`): an image layer that
	 * does this later wraps the <img> in <picture> with a <source> of that
	 * type built the same way, and only a browser that takes that <source>
	 * fetches a typed preload. Every href and srcset URL must then be the
	 * original or its sibling in that one format, with the same
	 * descriptors. Only the file name in the URL's path may change; the
	 * query and fragment stay as they are. The <img> must quote its `src`,
	 * as the image layer only wraps such a tag. Anything else would fetch
	 * a file the page does not.
	 *
	 * @param array<string,string> $hint       The preload's attributes.
	 * @param string               $src_key    The <img> src's asset key.
	 * @param string[]             $set        The <img> srcset's fetch set.
	 * @param bool                 $quoted_src Whether the <img> quotes its src.
	 */
	private static function hint_fetches( array $hint, string $src_key, array $set, bool $quoted_src = true ): bool {
		$href = Cdn_Rewriter::asset_key( html_entity_decode( $hint['href'] ?? '', ENT_QUOTES ), self::$cdn_context );
		$hint_set = self::fetch_set( $hint['imagesrcset'] ?? '' );
		if ( null === $href || null === $hint_set || count( $hint_set ) !== count( $set ) ) {
			return false;
		}
		if ( ! isset( $hint['type'] ) ) {
			return $href === $src_key && $hint_set === $set;
		}
		if ( ! $quoted_src || ! preg_match( '#^image/(webp|avif)$#D', strtolower( trim( html_entity_decode( $hint['type'], ENT_QUOTES ) ) ), $format ) ) {
			return false;
		}
		// The original of a URL whose path is its sibling in this format,
		// or the URL itself. The query and fragment are kept as they are.
		$original = static function ( string $url ) use ( $format ): string {
			$cut  = strcspn( $url, '?#' );
			$path = (string) preg_replace( '#(\.(?:jpe?g|png))\.' . $format[1] . '$#iD', '$1', substr( $url, 0, $cut ) );
			return $path . substr( $url, $cut );
		};
		if ( $original( $href ) !== $src_key || $href === $src_key ) {
			return false;
		}
		$back = array_map(
			static function ( string $entry ) use ( $original ): string {
				[ $url, $descriptor ] = explode( "\n", $entry, 2 );
				return $original( $url ) . "\n" . $descriptor;
			},
			$hint_set
		);
		sort( $back, SORT_STRING );
		return $back === $set;
	}

	/**
	 * An <img> made lazy, where the Lazy module would make it lazy: while it
	 * lazy-loads images, the tag carries no `data-skip-lazy` or
	 * `data-no-lazy`, and matches none of its exclusions. An `eager` stays
	 * unless the Lazy module wrote it in this request only because the
	 * image was one of the first (Lazy_Loader::budget_eager_images()), for a
	 * tag with this src and srcset: that budget assumed one hero for every
	 * device. An author's `eager` stays.
	 */
	private static function lazy_if_allowed( string $tag ): string {
		if ( null === self::$lazy_rules || false !== stripos( $tag, 'data-skip-lazy' ) || false !== stripos( $tag, 'data-no-lazy' )
			|| self::matches_any( $tag, self::$lazy_rules ) ) {
			return $tag;
		}
		$loading = strtolower( trim( html_entity_decode( (string) self::attribute( $tag, 'loading' ), ENT_QUOTES ) ) );
		if ( 'lazy' === $loading ) {
			return $tag;
		}
		if ( 'eager' === $loading ) {
			$src       = html_entity_decode( (string) self::attribute( $tag, 'src' ), ENT_QUOTES );
			$srcset    = html_entity_decode( (string) self::attribute( $tag, 'srcset' ), ENT_QUOTES );
			$by_budget = false;
			foreach ( Lazy_Loader::budget_eager_images() as $written ) {
				$by_budget = $by_budget || ( self::same_url( $written['src'], $src ) && self::same_srcset( $written['srcset'], $srcset ) );
			}
			if ( ! $by_budget ) {
				return $tag;
			}
		}
		return self::force_lazy( $tag );
	}

	/** Whether two srcsets offer the same files with the same descriptors. */
	private static function same_srcset( string $a, string $b ): bool {
		$set_a = self::fetch_set( $a );
		return null !== $set_a ? $set_a === self::fetch_set( $b ) : self::normalized_space( $a ) === self::normalized_space( $b );
	}

	/**
	 * Whether a lazy <img> with this srcset and sizes fetches a file no
	 * preload can name: width descriptors with `sizes="auto"` and nothing
	 * after it. The browser then picks by the image's layout width.
	 */
	private static function auto_sizes_unprovable( string $srcset, string $sizes ): bool {
		$set = self::fetch_set( $srcset );
		if ( null === $set || count( $set ) < 2 || ! preg_match( '/\n[0-9]+w$/D', $set[0] ) ) {
			return false;
		}
		$sizes = html_entity_decode( $sizes, ENT_QUOTES );
		return (bool) preg_match( '/^\s*auto\s*(?:,|$)/i', $sizes ) && '' === self::without_auto_sizes( $sizes );
	}

	/**
	 * A preloaded <img> without a leading `auto` in its `sizes`. A scoped
	 * one stays lazy, and a lazy <img> reads `auto` as its layout width,
	 * while its preload read the rest of the list: the browser fetched both
	 * files. The <img> keeps the rest, the value `imagesizes` has, or loses
	 * `sizes` when nothing is left.
	 */
	private static function without_auto_sizes_attr( string $tag ): string {
		foreach ( self::attribute_spans( $tag ) as [ $key, $held, $at, $end ] ) {
			if ( 'sizes' !== $key ) {
				continue;
			}
			$sizes = html_entity_decode( $held, ENT_QUOTES );
			if ( ! preg_match( '/^\s*auto\s*(?:,|$)/i', $sizes ) ) {
				return $tag;
			}
			$rest = self::without_auto_sizes( $sizes );
			if ( '' === $rest ) {
				return self::remove_attribute( $tag, 'sizes', '', -1 );
			}
			return substr_replace( $tag, 'sizes="' . esc_attr( $rest ) . '"', $at, $end - $at );
		}
		return $tag;
	}

	/** A decoded `sizes` value without a leading `auto` entry. */
	private static function without_auto_sizes( string $sizes ): string {
		return trim( (string) preg_replace( '/^\s*auto\s*(?:,|$)/i', '', $sizes ) );
	}

	/** Compare final fetches rather than format-sibling image identity. */
	private static function preload_covered( string $html, string $intent ): bool {
		$wanted = self::tag_attrs( $intent );
		$href = Cdn_Rewriter::asset_key( $wanted['href'] ?? '', self::$cdn_context );
		if ( null === $href ) {
			return false;
		}
		foreach ( self::real_tags( $html, array( 'link' ) ) as $match ) {
			$attrs = self::tag_attrs( $match[0] );
			$rels = preg_split( '/\s+/', strtolower( $attrs['rel'] ?? '' ) );
			if ( ! in_array( 'preload', $rels, true ) || 'image' !== strtolower( $attrs['as'] ?? '' )
				|| $href !== Cdn_Rewriter::asset_key( $attrs['href'] ?? '', self::$cdn_context )
				|| ( $attrs['type'] ?? '' ) !== ( $wanted['type'] ?? '' )
				|| self::normalized_space( strtolower( $attrs['media'] ?? '' ) ) !== self::normalized_space( strtolower( $wanted['media'] ?? '' ) ) ) {
				continue;
			}
			$set = self::fetch_set( $attrs['imagesrcset'] ?? '' );
			$wanted_set = self::fetch_set( $wanted['imagesrcset'] ?? '' );
			// A CORS or referrer-policy preload is a different request from
			// a plain <img>, so it covers nothing the <img> fetches.
			if ( self::request_mode( $attrs ) !== self::request_mode( $wanted ) ) {
				continue;
			}
			if ( null !== $set && null !== $wanted_set && $set === $wanted_set
				&& ( empty( $set ) || self::normalized_space( $attrs['imagesizes'] ?? '' ) === self::normalized_space( $wanted['imagesizes'] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The request settings a preload must share with the image it covers:
	 * the CORS mode (a bare or unknown `crossorigin` is `anonymous`) and the
	 * referrer policy.
	 *
	 * @param array<string,string> $attrs From tag_attrs().
	 * @return array{0:string,1:string}
	 */
	private static function request_mode( array $attrs ): array {
		$cors = '';
		if ( isset( $attrs['crossorigin'] ) ) {
			$cors = 'use-credentials' === strtolower( html_entity_decode( $attrs['crossorigin'], ENT_QUOTES ) ) ? 'use-credentials' : 'anonymous';
		}
		return array( $cors, strtolower( self::normalized_space( $attrs['referrerpolicy'] ?? '' ) ) );
	}

	private static function normalized_space( string $value ): string {
		return (string) preg_replace( '/\s+/', ' ', trim( html_entity_decode( $value, ENT_QUOTES ) ) );
	}

	/** @return string[]|null Sorted final URL/descriptor pairs, or null for an unreadable set. */
	private static function fetch_set( string $srcset ): ?array {
		if ( '' === trim( $srcset ) ) {
			return array();
		}
		$out = array();
		$descriptors = array();
		$kind = null;
		foreach ( explode( ',', html_entity_decode( $srcset, ENT_QUOTES ) ) as $entry ) {
			$parts = preg_split( '/\s+/', trim( $entry ) );
			$url = Cdn_Rewriter::asset_key( $parts[0] ?? '', self::$cdn_context );
			if ( null === $url || count( $parts ) > 2 ) {
				return null;
			}
			$descriptor = $parts[1] ?? '1x';
			if ( preg_match( '/^([0-9]+)w$/D', $descriptor, $number ) ) {
				$unit = 'w';
			} elseif ( preg_match( '/^((?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)x$/D', $descriptor, $number ) ) {
				$unit = 'x';
			} else {
				return null;
			}
			$value = (float) $number[1];
			$key = $unit . ':' . (string) $value;
			// Invalid or ambiguous sets must not suppress a usable preload.
			if ( ! is_finite( $value ) || $value <= 0 || isset( $descriptors[ $key ] ) || ( null !== $kind && $kind !== $unit ) ) {
				return null;
			}
			$descriptors[ $key ] = true;
			$kind = $unit;
			$out[] = $url . "\n" . $descriptor;
		}
		$out = array_values( array_unique( $out ) );
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Traverse real opening tags without interpreting quoted text or inert bodies.
	 *
	 * @param string[] $names Tags to collect.
	 * @return array<int,array{0:string,1:int}> Tag and byte offset.
	 */
	private static function real_tags( string $html, array $names ): array {
		$out = array();
		$i = 0;
		$inert = 0;
		while ( false !== ( $lt = strpos( $html, '<', $i ) ) ) {
			if ( 0 === substr_compare( $html, '<!--', $lt, 4 ) ) {
				$close = strpos( $html, '-->', $lt + 2 );
				if ( false === $close ) {
					break;
				}
				$i = $close + 3;
				continue;
			}
			if ( ! preg_match( '#\G<(/?)([a-z][a-z0-9-]*)(?=[\s/>])#i', $html, $token, 0, $lt ) ) {
				$i = $lt + 1;
				continue;
			}
			$gt = self::tag_end( $html, $lt + strlen( $token[0] ) );
			if ( null === $gt ) {
				break;
			}
			$i = $gt + 1;
			$name = strtolower( $token[2] );
			// Measured: <template> nests on its own count, and a browser with
			// scripting on reads <noscript> as raw text to its own end tag. A
			// shared count let a stray </noscript> inside a template expose
			// its images, and a <template> inside noscript hide the rest of
			// the page. (#822)
			$opaque = self::$bounded ? array( 'template' ) : array( 'template', 'noscript' );
			if ( in_array( $name, $opaque, true ) ) {
				$inert = '/' === $token[1] ? max( 0, $inert - 1 ) : $inert + 1;
				continue;
			}
			if ( '/' === $token[1] ) {
				continue;
			}
			if ( 0 === $inert && 'noscript' !== $name && ( empty( $names ) || in_array( $name, $names, true ) ) ) {
				$out[] = array( substr( $html, $lt, $gt + 1 - $lt ), $lt );
			}
			if ( self::$bounded && in_array( $name, array( 'script', 'style', 'textarea', 'title', 'noscript', 'iframe', 'noembed', 'noframes', 'xmp' ), true ) ) {
				$close = self::raw_text_close( $html, $i, $name );
				$gt    = null === $close ? null : self::tag_end( $html, $close + 2 + strlen( $name ) );
				if ( null === $gt ) {
					break;
				}
				$i = $gt + 1;
			} elseif ( in_array( $name, array( 'script', 'style', 'textarea', 'title' ), true ) ) {
				if ( ! preg_match( '#</' . $name . '\s*>#i', $html, $close, PREG_OFFSET_CAPTURE, $i ) ) {
					break;
				}
				$i = $close[0][1] + strlen( $close[0][0] );
			}
		}
		return $out;
	}

	/**
	 * Offset of the end tag that closes a raw-text element whose body starts
	 * at $from, or null when it never closes. An end tag counts only when the
	 * name is followed by whitespace, `/` or `>`, as in the HTML tokenizer.
	 */
	private static function raw_text_close( string $html, int $from, string $name ): ?int {
		if ( 'script' === $name ) {
			return self::script_close( $html, $from );
		}
		return preg_match( '#</' . $name . '(?=[\t\n\f\r />])#i', $html, $m, PREG_OFFSET_CAPTURE, $from ) ? $m[0][1] : null;
	}

	/**
	 * Offset of the `</script` that ends a script body, following the HTML
	 * tokenizer's escaped and double-escaped states. Inside `<!--`, a
	 * `<script>` opens a double-escaped run in which `</script>` does not end
	 * the script; `-->` leaves both states. Each search starts past the last
	 * token, so the scan stays linear.
	 */
	private static function script_close( string $html, int $at ): ?int {
		$state = 0; // 0 script data, 1 escaped, 2 double-escaped.
		while ( preg_match( '#<!--|-->|<(/?)script(?=[\t\n\f\r />])#i', $html, $m, PREG_OFFSET_CAPTURE, $at ) ) {
			[ $token, $pos ] = $m[0];
			if ( '<!--' === $token ) {
				$state = 0 === $state ? 1 : $state;
				// Its dashes can also close it, as in `<!-->`.
				$at = $pos + 2;
				continue;
			}
			$at = $pos + strlen( $token );
			if ( '-->' === $token ) {
				$state = 0;
			} elseif ( '/' === $m[1][0] ) {
				if ( 2 !== $state ) {
					return $pos;
				}
				$state = 1;
			} elseif ( 1 === $state ) {
				$state = 2;
			}
		}
		return null;
	}

	/**
	 * The original of a modern-format sibling that appends its extension,
	 * `hero.png.webp` → `hero.png`, the naming ShortPixel, Imagify and other
	 * image plugins use. Any other URL comes back unchanged.
	 */
	private static function format_original( string $url ): string {
		return (string) preg_replace( '#(\.(?:jpe?g|png))\.(?:webp|avif)(?=$|\?)#i', '$1', $url );
	}

	/** Whether one of the URLs in a srcset IS $url (not merely contains it). */
	private static function srcset_has( string $srcset, string $url ): bool {
		foreach ( explode( ',', $srcset ) as $entry ) {
			$candidate = strtok( trim( $entry ), " \t\n" );
			if ( false !== $candidate && self::same_url( $candidate, $url ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Promote an <img> to the LCP element: force fetchpriority="high" and
	 * strip any loading="lazy" so the browser loads it immediately. Both are
	 * idempotent. `loading="lazy"` is REMOVED rather than flipped to "eager"
	 * because eager is the default; a bare tag with fetchpriority="high" is
	 * the canonical high-priority-image form.
	 */
	private static function promote_lcp_img( string $tag ): string {
		$tag = self::set_fetchpriority( $tag );
		// Drop loading="lazy" (WP core adds it by default). Leave other
		// loading values (e.g. an explicit eager) intact — only lazy hurts.
		if ( self::$bounded ) {
			return self::remove_attribute( $tag, 'loading', 'lazy', -1 );
		}
		$tag = preg_replace( '#\s*\bloading=(["\'])\s*lazy\s*\1#i', '', $tag );
		return (string) $tag;
	}

	/**
	 * Add fetchpriority="high" to an <img> tag. Idempotent — an existing
	 * fetchpriority value is normalised to high rather than duplicated.
	 */
	private static function set_fetchpriority( string $tag ): string {
		if ( self::$bounded ) {
			foreach ( self::attribute_spans( $tag ) as [ $name, , $at, $end ] ) {
				if ( 'fetchpriority' === $name ) {
					return substr_replace( $tag, 'fetchpriority="high"', $at, $end - $at );
				}
			}
		} elseif ( preg_match( '#\bfetchpriority=(["\']).*?\1#i', $tag ) ) {
			return (string) preg_replace( '#\bfetchpriority=(["\']).*?\1#i', 'fetchpriority="high"', $tag, 1 );
		}
		// Insert right after "<img".
		return (string) preg_replace( '#<img\b#i', '<img fetchpriority="high"', $tag, 1 );
	}

	/**
	 * Inject the assembled hint markup into <head>, before the first
	 * stylesheet so the preloads are discovered before the render-blocking
	 * CSS. An inline <style> counts as a stylesheet: Critical CSS inlines its
	 * fold blob ahead of every <link>, and a preload placed after a 79 KB
	 * blob reached the browser late enough that on some PageSpeed runs the
	 * hero image only started after the head's blocking scripts, which
	 * doubled mobile LCP. Falls back to after <head>, then prepend.
	 */
	private static function inject_into_head( string $html, string $hints, bool $matched = false ): string {
		// A preload with `media` must wait for <meta name="viewport">, and so
		// must a matched preload with a responsive set: its `imagesizes` is
		// read at the viewport width.
		$media = false !== strpos( $hints, ' media="' ) || ( $matched && false !== strpos( $hints, ' imagesrcset="' ) );
		$pos   = self::head_insert_offset( $html, $media );
		if ( null !== $pos ) {
			// Byte-for-byte what earlier versions wrote: no newline ahead of
			// an unscoped hint that lands right before a stylesheet.
			$sep = ( ! $media && preg_match( '#\G<(?:link|style)\b#i', $html, $unused, 0, $pos ) ) ? '' : "\n";
			return substr( $html, 0, $pos ) . $sep . $hints . substr( $html, $pos );
		}
		// The head could not be read: the placement this had before.
		if ( preg_match( '#<link\b[^>]*rel=["\']stylesheet["\'][^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$pos = $m[0][1];
			return substr( $html, 0, $pos ) . $hints . substr( $html, $pos );
		}
		if ( preg_match( '#<head\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$pos = $m[0][1] + strlen( $m[0][0] );
			return substr( $html, 0, $pos ) . "\n" . $hints . substr( $html, $pos );
		}
		// No head at all — prepend (degenerate documents).
		return $hints . $html;
	}

	/**
	 * Where the hints go: before the first stylesheet in the head, a
	 * <link rel="stylesheet"> or an inline <style>, or right after <head>
	 * when there is none. A media-scoped preload also never goes ahead of
	 * <meta name="viewport">. Null when the head could not be read.
	 *
	 * A preload's `media` is evaluated when the parser reaches the link, and
	 * until the viewport meta is parsed a phone lays out at its default
	 * desktop width. A `(min-width: 768px)` preload placed earlier matched on
	 * phones too and fetched the desktop hero at high priority.
	 *
	 * Reads only the head, tag by tag, so a viewport meta or a stylesheet
	 * written inside a script string, a comment or an attribute value is
	 * never taken for a real one. That put the hints inside a script, which
	 * then threw a SyntaxError. A pattern over the whole page did the same
	 * job but could give up on a large inline block, and then searched the
	 * raw markup.
	 *
	 * @param bool $after_viewport Whether the hints must follow the viewport meta.
	 * @return int|null Byte offset in $html.
	 */
	private static function head_insert_offset( string $html, bool $after_viewport ) {
		$len        = strlen( $html );
		$i          = 0;
		$head_start = null;
		$stylesheet = null;
		$viewport   = null;
		while ( $i < $len ) {
			$lt = strpos( $html, '<', $i );
			if ( false === $lt ) {
				break;
			}
			if ( 0 === substr_compare( $html, '<!--', $lt, 4 ) ) {
				// `<!-->` and `<!--->` close at once, so look from the second dash.
				$close = strpos( $html, '-->', $lt + 2 );
				if ( false === $close ) {
					return null;
				}
				$i = $close + 3;
				continue;
			}
			if ( ! preg_match( '#\G<(/?)([a-z][a-z0-9-]*)#i', $html, $t, 0, $lt ) ) {
				$i = $lt + 1;
				continue;
			}
			$gt = self::tag_end( $html, $lt + strlen( $t[0] ) );
			if ( null === $gt ) {
				return null;
			}
			$name = strtolower( $t[2] );
			$tag  = substr( $html, $lt, $gt + 1 - $lt );
			$i    = $gt + 1;

			if ( '/' === $t[1] ) {
				if ( 'head' === $name ) {
					break;
				}
				continue;
			}
			if ( 'head' === $name ) {
				$head_start = $i;
				continue;
			}
			if ( 'body' === $name ) {
				break;
			}
			if ( in_array( $name, array( 'script', 'style', 'noscript', 'template', 'title', 'textarea' ), true ) ) {
				$close = stripos( $html, '</' . $name, $i );
				if ( false === $close ) {
					return null;
				}
				$i = $close;
				if ( 'style' !== $name || null === $head_start || null !== $stylesheet ) {
					continue;
				}
				if ( ! $after_viewport || null !== $viewport ) {
					return $lt;
				}
				$stylesheet = $lt;
				continue;
			}
			if ( null === $head_start ) {
				continue;
			}
			if ( 'link' !== $name && 'meta' !== $name ) {
				continue;
			}
			$attrs = self::tag_attrs( $tag );
			if ( null === $stylesheet && 'link' === $name && 'stylesheet' === strtolower( $attrs['rel'] ?? '' ) ) {
				if ( ! $after_viewport || null !== $viewport ) {
					return $lt;
				}
				$stylesheet = $lt;
				continue;
			}
			if ( $after_viewport && null === $viewport && 'meta' === $name && 'viewport' === strtolower( $attrs['name'] ?? '' ) ) {
				if ( null !== $stylesheet ) {
					return $i;
				}
				$viewport = $i;
			}
		}
		if ( null !== $stylesheet ) {
			return $stylesheet;
		}
		return $viewport ?? $head_start;
	}

	/**
	 * A tag's attributes, read in order so a quoted value is consumed whole:
	 * `content="name=viewport"` is a content attribute, not a name.
	 *
	 * @return array<string,string> Lowercase name => trimmed value; the first of a repeated name wins.
	 */
	private static function tag_attrs( string $tag ): array {
		$out = array();
		if ( self::$bounded ) {
			foreach ( self::attribute_spans( $tag ) as [ $key, $value ] ) {
				if ( ! isset( $out[ $key ] ) ) {
					$out[ $key ] = trim( $value );
				}
			}
			return $out;
		}
		preg_match_all( '#\s([^\s=/>"\']+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?#', $tag, $m, PREG_SET_ORDER );
		foreach ( $m as $a ) {
			$key = strtolower( $a[1] );
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = trim( trim( $a[2] ?? '', '"\'' ) );
			}
		}
		return $out;
	}

	/**
	 * Offset of the `>` that ends a tag whose attributes start at $from,
	 * stepping over quoted values so `content="a>b"` does not end it early.
	 *
	 * @return int|null
	 */
	private static function tag_end( string $html, int $from ) {
		if ( self::$bounded ) {
			return self::scan_attributes( $html, $from )[1];
		}
		// Jump to the next quote or `>`, then over the whole quoted value: the
		// same answer as reading one byte at a time, which cost milliseconds
		// over the hundreds of tags a page holds. (#1028)
		$len = strlen( $html );
		$j   = $from;
		while ( $j < $len ) {
			$j += strcspn( $html, '"\'>', $j );
			if ( $j >= $len ) {
				return null;
			}
			if ( '>' === $html[ $j ] ) {
				return $j;
			}
			$close = strpos( $html, $html[ $j ], $j + 1 );
			if ( false === $close ) {
				return null;
			}
			$j = $close + 1;
		}
		return null;
	}
}
