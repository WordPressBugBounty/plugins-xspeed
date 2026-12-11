<?php
/**
 * Asset minifier — HTML, CSS, JS.
 *
 * Uses matthiasmullie/minify for CSS/JS. Local enqueued assets are minified
 * once, cached on disk, and the loader URL is rewritten to point at the
 * cached file.
 *
 * @package XSpeed
 */

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

class Minifier {

	const MIN_SUBDIR = 'min';

	/**
	 * Absolute path to the minified-cache directory. Always derived from
	 * XSPEED_CACHE_DIR (the plugin's own cache root) — never assembled from
	 * arbitrary URL fragments.
	 */
	public static function min_dir() {
		return trailingslashit( XSPEED_CACHE_DIR ) . self::MIN_SUBDIR;
	}

	/**
	 * Public URL of the minified-cache directory. Built from content_url() +
	 * the known relative path, not by string-replacing WP_CONTENT_DIR out of
	 * a filesystem path (which would assume the filesystem layout matches
	 * the URL layout — it does not on Bedrock-style installs, multisite with
	 * mapped domains, or any setup with a relocated wp-content).
	 */
	private static function min_url() {
		// XSPEED_CACHE_DIR lives under wp-content (defined in xspeed.php as
		// WP_CONTENT_DIR . '/cache/xspeed'), so the URL is content_url() +
		// the known suffix. We do not derive URLs from arbitrary filesystem
		// paths anywhere in this plugin.
		$url = trailingslashit( content_url( 'cache/xspeed' ) ) . self::MIN_SUBDIR;
		// Force the site's scheme: content_url() derives its scheme from
		// is_ssl(), which is false behind a TLS-terminating reverse proxy, so
		// it can emit an http:// URL on an https page — the browser then blocks
		// the minified stylesheet as mixed content and the page renders
		// unstyled. Match home_url()'s registered scheme instead. (FBS-83633)
		$scheme = wp_parse_url( home_url(), PHP_URL_SCHEME ) ?: 'https';
		return set_url_scheme( $url, $scheme );
	}

	public function __construct() {
		// Only run on the frontend — never minify wp-admin, AJAX, REST or cron
		// asset URLs. Page caching already handles the logged-in case for
		// the HTML response; minify scope is the public frontend.
		if ( is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		// Settings now live in the per-module option (xspeed_module_minify),
		// owned by XSpeed\Modules\Minify\MinifyModule. We read through
		// Settings_Manager so schema-validated values are returned even
		// if the option was hand-edited.
		// Every hook below needs one of these on. MinifyModule lists them
		// in PLAIN_FIELDS. Asked before the builder check below, which asks
		// the page builders themselves (Elementor loads the page's document
		// for it): with every option off there is nothing to skip. (#1159)
		if ( Settings_Manager::plain_fields_empty( 'minify', array_keys( \XSpeed\Modules\Minify\MinifyModule::PLAIN_FIELDS ) ) ) {
			return;
		}

		// A page-builder editing screen is a front-end URL, so none of the
		// guards above catch it. Optimizing it breaks the editor outright --
		// Combine JS reorders the builder's own dependency graph and the
		// toolbar never renders. There is no speed to win on a logged-in,
		// uncacheable editing request anyway. (#281)
		if ( Builder_Editor::is_active() ) {
			return;
		}
		$opts = Settings_Manager::get( 'minify' );

		if ( ! empty( $opts['minify_css'] ) ) {
			add_filter( 'style_loader_src', array( __CLASS__, 'rewrite_style' ), 10, 2 );
		}
		if ( ! empty( $opts['minify_js'] ) ) {
			add_filter( 'script_loader_src', array( __CLASS__, 'rewrite_script' ), 10, 2 );
			// The src rewrite above runs before any plugin's own
			// `script_loader_tag` filter can stamp data-no-minify /
			// data-no-optimize onto the tag, so the marker arrives too late
			// to prevent it. Priority 15: after third-party tag filters at
			// the default 10 have printed their markers, before our defer
			// (20) and delay (30) look at the tag. (#456)
			add_filter( 'script_loader_tag', array( Minify_Filters::class, 'restore_marked_script_src' ), 15, 3 );
			add_filter( 'xspeed_cache_final_html', array( Minify_Filters::class, 'restore_preload_hints' ), 4 );
			// The filter above fires only on a cacheable MISS. Logged-in
			// visitors, excluded URLs (Borlabs runs on the cart and
			// checkout too) and sites with the page cache off get the same
			// pass from a buffer of our own. It returns at once unless a
			// script was restored, and on a cacheable request it runs before
			// the cache's buffer, so the stored page is already right. (#644)
			add_action(
				'template_redirect',
				static function () {
					// A form post or a JSON request is not a page. (#1015)
					if ( Html_Buffer::may_open() ) {
						ob_start( Html_Buffer::guard( array( Minify_Filters::class, 'restore_preload_hints' ) ) );
					}
				},
				9
			);
		}

		// Phase 4.1a — filter-only "smarter minifier" features. Each is
		// gated on its own toggle so users can enable any subset.
		if ( ! empty( $opts['remove_query_strings'] ) ) {
			add_filter( 'style_loader_src',  array( Minify_Filters::class, 'strip_version_query' ), 20 );
			add_filter( 'script_loader_src', array( Minify_Filters::class, 'strip_version_query' ), 20 );
		}
		if ( ! empty( $opts['defer_js'] ) ) {
			add_filter( 'script_loader_tag', array( Minify_Filters::class, 'defer_script_tag' ), 20, 3 );
			// A consent banner pasted into the theme never reaches
			// script_loader_tag, so the opt-in defer needs the buffer too.
			if ( ! empty( $opts['defer_consent'] ) ) {
				add_filter( 'xspeed_cache_final_html', array( Minify_Filters::class, 'defer_raw_consent_tags' ), 19 );
			}
			// jQuery and the inline code after it, on the finished page only:
			// after both Delay JS sweeps (20, 21), before the transition
			// hold (26) prints its own inline script. Our own buffer covers
			// the requests the page cache does not buffer.
			if ( ! empty( $opts['defer_inline_js'] ) ) {
				add_filter( 'xspeed_cache_final_html', array( Defer_Inline::class, 'process' ), 25 );
				Defer_Inline::boot();
			}
		}
		if ( ! empty( $opts['delay_js'] ) ) {
			// Delay applies a transform that's mutually exclusive with
			// plain defer — when both are on, delay wins (the bootstrap
			// will re-attach as a regular <script> on interaction).
			add_filter( 'script_loader_tag', array( Minify_Filters::class, 'delay_script_tag' ), 30, 3 );
			// Smart Delay: a delayed handle's before/after snippets park with
			// it, or the inline consumer would run at parse time against a
			// global that now arrives on first interaction. This filter fires
			// for every inline script WordPress prints, so it also covers
			// pages the cache buffer never filters.
			add_filter( 'wp_inline_script_attributes', array( Minify_Filters::class, 'park_smart_inline' ), 30, 2 );
			// A snippet never stays parked behind a live script. Runs after
			// the late opt-out revert, which can un-delay the tag.
			add_filter( 'script_loader_tag', array( Minify_Filters::class, 'unpark_orphaned_smart_inline' ), Minify_Filters::late_opt_out_priority() + 1, 3 );
			add_action( 'wp_footer',         array( Minify_Filters::class, 'print_delay_bootstrap' ), 1000 );
			// script_loader_tag only fires for wp_enqueue_script()'d assets.
			// Analytics / pixel / chat-widget tags printed straight into
			// wp_head bypass it, and those are usually the heaviest scripts
			// on the page — so sweep the finished buffer too. Runs before
			// minify_html (same filter, default priority) and is baked into
			// the cache file, so it replays on static hits where PHP never
			// boots.
			add_filter( 'xspeed_cache_final_html', array( Minify_Filters::class, 'delay_raw_script_tags' ), 20 );
			// The vendors' own install snippets are INLINE (no src at all),
			// so the src sweep above never sees them; this one parks an
			// inline body that names a known third-party host.
			add_filter( 'xspeed_cache_final_html', array( Minify_Filters::class, 'delay_inline_snippets' ), 21 );
			// A Revolution Slider whose init was just parked gets a poster of
			// its first slide, so the hero is not empty until interaction.
			add_filter( 'xspeed_cache_final_html', array( Delay_Compat::class, 'revslider_posters' ), 22 );
			// Both of the above for pages the cache does not store, such as a
			// logged-in visitor's. A page with no delayed slider file passes
			// through unchanged.
			add_action(
				'template_redirect',
				static function () {
					if ( Html_Buffer::may_open() ) {
						ob_start( Html_Buffer::guard( array( Delay_Compat::class, 'buffer' ) ) );
					}
				},
				9
			);
			// Elementor's entrance-animation elements are hidden until its
			// frontend script runs; when that script is delayed, show them.
			add_action( 'wp_head',           array( Minify_Filters::class, 'print_entrance_animation_reveal' ), 1 );
			// Same for the Bridge theme's logo.
			add_action( 'wp_head',           array( Minify_Filters::class, 'print_bridge_logo_reveal' ), 1 );
		}

		// Everything above honors data-no-optimize / data-no-minify, but
		// only sees markers stamped before priority 30. Borlabs Cookie
		// stamps at 100, so its consent config was minified AND delayed
		// despite carrying both markers. Snapshot the tag before our
		// transforms (9) and hand the original back if a marker turns up
		// after them (1000, past Borlabs' own 100 and 999). Registered
		// whenever any of the three is on,
		// since each one is individually enough to damage a marked
		// script. (#469)
		if ( ! empty( $opts['minify_js'] ) || ! empty( $opts['defer_js'] ) || ! empty( $opts['delay_js'] ) ) {
			add_filter( 'script_loader_tag', array( Minify_Filters::class, 'snapshot_tag' ), 9, 3 );
			add_filter(
				'script_loader_tag',
				array( Minify_Filters::class, 'revert_late_marked_tag' ),
				Minify_Filters::late_opt_out_priority(),
				3
			);
		}
		if ( ! empty( $opts['async_css'] ) ) {
			add_filter( 'style_loader_tag',  array( Minify_Filters::class, 'async_style_tag' ), 20, 2 );
			// style_loader_tag only fires for wp_enqueue_style()'d sheets.
			// Themes print Google/Bunny/Typekit font CSS as literal <link>
			// markup in the head, so those sheets never reach the filter and
			// stay render-blocking — sweep the finished buffer for the known
			// font-CSS hosts. Baked into the cache file, so it replays on
			// static hits where PHP never boots.
			add_filter( 'xspeed_cache_final_html', array( Minify_Filters::class, 'async_raw_font_css_links' ), 22 );
			// Holds CSS transitions while async stylesheets replace the
			// critical CSS. Runs after every script pass so its own
			// inline script is never deferred or delayed.
			add_filter( 'xspeed_cache_final_html', array( Minify_Filters::class, 'hold_transitions_for_async_css' ), 26 );
			// Last, after any extension's own stylesheet deferral, so a page
			// counts as left alone only when nothing deferred it. (#553)
			add_filter( 'xspeed_cache_final_html', array( Minify_Filters::class, 'record_async_css_outcome' ), 27 );
		}

		/*
		 * CSS combining runs on the FINISHED HTML, not the enqueue queue.
		 *
		 * The queue-walking version could not be made correct: whatever it
		 * wrote at priority 999, WordPress edited afterwards. Core's
		 * wp_maybe_inline_styles() inlines any queued handle carrying a `path`
		 * and sets src=false on it, which silently threw away the combined URL
		 * and took the sheets we had blanked with it — six stylesheets became
		 * one and the site rendered unstyled. See Css_Combine_Buffer's header
		 * for the full trace. (#195)
		 *
		 * Two entry points, because the page cache's filter is not always
		 * available: `xspeed_cache_final_html` fires only on a cacheable MISS,
		 * so on a site with the cache off — or on an excluded URL like /cart —
		 * combining would silently stop working. Css_Combine_Buffer::boot()
		 * opens its own buffer in exactly those cases and no-ops otherwise, so
		 * the page is transformed once either way.
		 */
		if ( ! empty( $opts['combine_css'] ) ) {
			add_filter( 'xspeed_cache_final_html', array( Css_Combine_Buffer::class, 'process' ), 5 );
			Css_Combine_Buffer::boot();
		}
		if ( ! empty( $opts['combine_js'] ) ) {
			// JS stays on the enqueue path for now: dependency order,
			// async/defer and wp_add_inline_script make it a different
			// problem, and the reported break is CSS-only. Moving it is worth
			// its own change rather than doubling the blast radius here.
			add_action( 'wp_enqueue_scripts', array( Asset_Combiner::class, 'combine_scripts' ), 999 );
		}
	}

	/**
	 * Tags where whitespace on either side never renders: block-level boxes,
	 * table parts, line breaks, <head> content, and SVG shapes (SVG draws text
	 * only inside <text>, which is not listed).
	 *
	 * This is a list of tags that are safe to strip, not of tags that are
	 * inline. The old inline list missed <input>, <svg>, <iframe>, custom
	 * elements and more, and an unlisted tag lost a space that renders: a
	 * radio ran into its label in Elementor Forms and Fluent Forms. A tag
	 * missing from this list keeps one space, which costs a byte at most.
	 * (#868, FBS-84090)
	 */
	private const BLOCK_TAGS = array(
		// Document and <head>. Not <meta> or <link>: schema.org microdata puts
		// them inside body text, where the spaces either side make the one
		// visible gap, and stripping both joined the words. (#868 review)
		'html', 'head', 'body', 'base', 'title', 'style', 'script', 'noscript',
		// Block-level boxes.
		'address', 'article', 'aside', 'blockquote', 'center', 'details', 'dialog', 'div',
		'dd', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form',
		'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup', 'hr', 'legend', 'li',
		'main', 'menu', 'nav', 'ol', 'p', 'pre', 'search', 'section', 'summary', 'ul',
		// Tables.
		'caption', 'col', 'colgroup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr',
		// Line breaks and select options.
		'br', 'optgroup', 'option',
		// SVG shapes and definitions.
		'circle', 'clippath', 'defs', 'ellipse', 'filter', 'g', 'line', 'lineargradient',
		'mask', 'path', 'pattern', 'polygon', 'polyline', 'radialgradient', 'rect', 'stop',
		'symbol', 'use',
	);

	/** True when whitespace beside $tag never renders, so it is safe to strip. */
	private static function is_block( string $tag ): bool {
		return in_array( strtolower( $tag ), self::BLOCK_TAGS, true );
	}

	/**
	 * Why minification is being skipped, when it is. '' when it will run.
	 *
	 * minify_html can read "on" in every settings surface while producing
	 * byte-identical HTML, because the guard below silently returns the
	 * input. Field report: a live site showed `minify_html: on` with 3,856
	 * indented lines in the delivered HTML and nothing anywhere explaining
	 * the contradiction — the setting looked broken rather than suppressed.
	 * Callers that report status MUST consult this so the refusal is
	 * visible. (Same class as Cache::static_rewrite_block_reason().)
	 *
	 * @return string 'wp_debug', 'filter', or ''.
	 */
	public static function skip_reason(): string {
		$debug_skip = defined( 'WP_DEBUG' ) && WP_DEBUG;
		if ( ! apply_filters( 'xspeed_skip_minify', $debug_skip ) ) {
			return '';
		}
		// Distinguish the built-in WP_DEBUG rule from a third party
		// filtering the escape hatch — the fixes are different.
		return $debug_skip ? 'wp_debug' : 'filter';
	}

	public static function minify_html( $html ) {
		if ( '' !== self::skip_reason() ) {
			return $html;
		}
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}

		// Every pass below can fail on a large page. PCRE returns null when a
		// pattern runs into pcre.backtrack_limit, and the next call turned that
		// null into ''. A 1.35 MB page with about 1 MB of inline Kadence CSS
		// came out as an empty document, which was signed, cached and served
		// as a 200 until purge (#1090). Any failure returns the input.
		$input = $html;

		$placeholders = array();
		$html         = self::stash_blocks( $html, $placeholders );
		if ( null === $html ) {
			return $input;
		}

		// Keep conditional comments, including the two markers of the
		// downlevel-revealed form (`<!-->` and `<!--<![endif]-->`). Thrive
		// wraps `<html>` in one; matching from its `<!-->` ran to the next
		// `-->` and deleted the tag, leaving an unclosed comment and a blank
		// page. (#758) `<!--->` is a complete, empty comment too, so it is
		// never taken as the start of one.
		$html = preg_replace( '/<!--(?!\[if|-?>|<!\[endif).*?-->/s', '', $html );
		if ( null === $html ) {
			return $input;
		}
		$html = preg_replace( '/\s+/', ' ', $html );
		if ( null === $html ) {
			return $input;
		}

		/*
		 * Collapse whitespace BETWEEN TAGS — but never where it is visible.
		 *
		 * Whitespace separating two INLINE elements is a real, rendered space:
		 * WooCommerce emits `</del> <ins>` for a sale price, and that single
		 * character is the gap between "$32.50" and "$29.50". Stripping it
		 * printed "$32.50$29.50" run together, and only with cache on — the
		 * un-minified page was fine. (FBS-84090)
		 *
		 * So the strip only applies when at least one side is a BLOCK-level
		 * (or non-rendered) tag, where the whitespace collapses away anyway.
		 * Every other boundary keeps its single space.
		 *
		 * The right-hand tag is matched by a lookahead. When the match consumed
		 * it, that tag could not be the left side of the next match, so every
		 * second boundary in a run like `<br> <input> <label>` was skipped: one
		 * radio lost its space and the next kept it, and `<tr> <td>` kept a
		 * stray one. (#868)
		 */
		$html = preg_replace_callback(
			// left tag name (may be a closing tag) … whitespace … (right tag name)
			'#</?([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*>\s+(?=</?([a-zA-Z][a-zA-Z0-9-]*))#',
			static function ( $m ) {
				$strip = self::is_block( $m[1] ) || self::is_block( $m[2] );
				return rtrim( $m[0] ) . ( $strip ? '' : ' ' );
			},
			$html
		);
		if ( null === $html ) {
			return $input;
		}
		$html = trim( $html );

		foreach ( $placeholders as $key => $original ) {
			$html = str_replace( $key, $original, $html );
		}

		return $html;
	}

	/**
	 * Swap each <pre>, <textarea>, <script> and <style> element for a
	 * placeholder, minifying script and style bodies on the way.
	 *
	 * The placeholder pass exists to protect content whose whitespace is
	 * significant (<pre>, <textarea>) and to keep the tag-boundary regex off
	 * script bodies. <style> and <script> were grouped in with them, so
	 * protection became a permanent exemption: on builder sites where most CSS
	 * is inline, a page with minify ON shipped fully indented. Their BODY is
	 * minified here, before it's stashed, so the outer passes still never see
	 * it. (#2)
	 *
	 * A scan, not one `<(tag)…>.*?</\1>` regex: the lazy `.*?` steps through
	 * every byte of the element, and a 1 MB inline stylesheet ran past
	 * pcre.backtrack_limit (#1090). Only the opening tag is matched by a
	 * pattern; the closing tag is found with stripos(). As with the regex, the
	 * closing tag is `</tag>` exactly, and an opening tag with none after it
	 * is left in place.
	 *
	 * @param string               $html         The page.
	 * @param array<string,string> $placeholders Filled with key => element.
	 * @return string|null The page with placeholders, or null when a pattern failed.
	 */
	private static function stash_blocks( string $html, array &$placeholders ): ?string {
		$out    = '';
		$offset = 0;
		$length = strlen( $html );

		while ( $offset < $length ) {
			$found = preg_match( '#<(pre|textarea|script|style)\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE, $offset );
			if ( false === $found ) {
				return null;
			}
			if ( 0 === $found ) {
				break;
			}

			$start    = $m[0][1];
			$tag      = strtolower( $m[1][0] );
			$body_at  = $start + strlen( $m[0][0] );
			$close    = '</' . $tag . '>';
			$close_at = stripos( $html, $close, $body_at );
			if ( false === $close_at ) {
				// No closing tag: the regex moved on past this opening tag.
				$out   .= substr( $html, $offset, $body_at - $offset );
				$offset = $body_at;
				continue;
			}

			$end                  = $close_at + strlen( $close );
			$key                  = '__XSPEED_PH_' . count( $placeholders ) . '__';
			$placeholders[ $key ] = self::minify_inline_block( substr( $html, $start, $end - $start ), $tag );

			$out   .= substr( $html, $offset, $start - $offset ) . $key;
			$offset = $end;
		}

		return $out . substr( $html, $offset );
	}

	public static function rewrite_style( $src, $handle ) {
		// On an RTL site, WP_Styles::do_item() runs this filter for
		// "{$handle}-rtl" on the LTR src, then swaps ".css" for "-rtl.css"
		// in whatever we return. A rewritten src became min/<key>-rtl.css,
		// a file we never write, and with `rtl => replace` the page lost the
		// stylesheet. Leave the src alone so core reaches the real -rtl.css.
		// (#768)
		if ( self::is_derived_rtl_handle( $handle ) ) {
			return $src;
		}
		return self::rewrite_asset( $src, 'css' );
	}

	/**
	 * Is $handle the "-rtl" handle core derives for a style whose RTL file
	 * it builds by renaming the LTR one?
	 *
	 * Only `rtl => true` and `rtl => 'replace'` work that way. A string is
	 * the RTL file's own URL, which core prints as it is, so that one is
	 * still minified.
	 *
	 * @param mixed $handle Handle passed to style_loader_src.
	 */
	private static function is_derived_rtl_handle( $handle ): bool {
		if ( ! is_string( $handle ) || strlen( $handle ) < 5 || '-rtl' !== substr( $handle, -4 ) ) {
			return false;
		}
		$styles = $GLOBALS['wp_styles'] ?? null;
		if ( ! is_object( $styles ) || 'rtl' !== ( $styles->text_direction ?? '' ) ) {
			return false;
		}
		$base = $styles->registered[ substr( $handle, 0, -4 ) ] ?? null;
		if ( ! is_object( $base ) || ! isset( $base->extra['rtl'] ) ) {
			return false;
		}
		return true === $base->extra['rtl'] || 'replace' === $base->extra['rtl'];
	}

	public static function rewrite_script( $src, $handle ) {
		$rewritten = self::rewrite_asset( $src, 'js' );

		// Remember the pre-minify URL for this handle. script_loader_tag
		// runs later and only ever sees the rewritten src (a hashed
		// /cache/xspeed/min/<key>.js path), so a user's URL-substring
		// delay/exclusion target would never match once minification is
		// on. Minify_Filters::original_src() gives those checks the URL
		// the user actually wrote their target against. (FBS field report)
		if ( is_string( $handle ) && '' !== $handle && is_string( $src ) && $src !== $rewritten ) {
			Minify_Filters::remember_original_src( $handle, $src );
		}

		return $rewritten;
	}

	/**
	 * Replace a local CSS/JS URL with a cached, minified equivalent.
	 *
	 * @param string $src      Original asset URL.
	 * @param string $type     'css' or 'js'.
	 * @return string          Possibly rewritten URL.
	 */
	private static function rewrite_asset( $src, $type ) {
		if ( ! is_string( $src ) || '' === $src ) {
			return $src;
		}

		// Skip already-minified files.
		if ( false !== strpos( $src, '.min.' ) ) {
			return $src;
		}

		// Skip anything we already produced. The Asset_Combiner minifies the
		// combined body itself before writing combined-<hash>.css under
		// min/combined/ (issue #331 — that used to be asserted here but was
		// not actually true, so the artifact shipped unminified), and enqueues it
		// as `xspeed-combined-css`; the per-file minifier used to re-minify
		// that combined output into a SECOND file (min/<hash2>.css) with its
		// own mtime-derived hash. The served HTML then pinned that second
		// hash, so a purge/regeneration (which changes the combined file's
		// mtime -> a new hash2) left the cached page pointing at a file that
		// no longer existed -> 404 -> unstyled/broken frontend. Leaving our
		// own cache output untouched keeps a single, stable URL end-to-end.
		if ( false !== strpos( $src, '/cache/xspeed/' ) ) {
			return $src;
		}

		// Resolve to a local path; bail if external or unresolvable.
		$path = self::url_to_path( $src );
		if ( ! $path || ! is_readable( $path ) ) {
			return $src;
		}

		// Nowhere to write means nothing to serve. Without this gate an
		// unwritable min/ cost a full minification on EVERY render, each one
		// thrown away when the write failed.
		if ( ! self::min_dir_writable() ) {
			return $src;
		}

		// The file is named after its minified CONTENT, found through a
		// per-source manifest that is validated by stat() alone on the hot
		// path. See Asset_Manifest for the rules. The old name was
		// md5(path|mtime): an in-place edit that kept the mtime served new
		// bytes under a URL cached for a year, an @import child's edit
		// changed nothing, and a touch with no change orphaned every cached
		// page that linked the old name.
		//
		// The swap variant of a stylesheet (Fonts → display_swap_in_css) has
		// different bytes from the same source, so it gets its own manifest
		// kind. Sharing 'css' would keep serving the other variant's file
		// after the setting changed, until the source itself changed.
		$kind = ( 'css' === $type && self::swap_font_display() ) ? 'css-swap' : $type;
		$key  = Asset_Manifest::key_for(
			$kind,
			$path,
			static function ( string $source ) use ( $type ): array {
				return 'css' === $type ? Asset_Manifest::css_dependencies( $source ) : array();
			},
			static function ( string $source ) use ( $type ) {
				return self::build( $source, $type );
			},
			static function ( string $key ) use ( $type ): bool {
				return file_exists( self::cache_path( $key, $type ) );
			}
		);
		if ( null === $key ) {
			return $src;
		}
		if ( 'css' === $type ) {
			self::$css_sources[ $key . '.css' ] = $path;
		}

		// A purge can leave this file behind a dropped manifest. Its mtime is
		// all Cache_GC has to go on once no local page references it.
		if ( ! Asset_Combiner::mark_in_use( self::cache_path( $key, $type ) ) ) { return $src; }

		// Return a URL to the cached file. Built from known constants — never
		// from str_replace on a filesystem path (which would assume the FS
		// layout mirrors the URL layout).
		return self::min_url() . '/' . $key . '.' . $type;
	}

	/**
	 * Whether min/ can be written, asked once per request.
	 *
	 * @var bool|null
	 */
	private static $writable = null;

	/**
	 * Minifications run by this process.
	 *
	 * @var int
	 */
	private static $builds = 0;

	/**
	 * Whether minified CSS gets font-display: swap, asked once per request.
	 *
	 * @var bool|null
	 */
	private static $swap_font_display = null;

	/**
	 * Source path of each stylesheet minified in this request, by the name of
	 * its min/ file.
	 *
	 * @var array<string,string>
	 */
	private static $css_sources = array();

	/** Forget the per-request answers. Tests only. */
	public static function reset_request_state(): void {
		self::$writable          = null;
		self::$builds            = 0;
		self::$swap_font_display = null;
		self::$css_sources       = array();
	}

	/**
	 * The sheet a min/ file in this request was built from, or null.
	 *
	 * The min/ name is a content hash, so it hides the source's path. CSS
	 * combining needs that path to keep a builder's per-post sheet out of the
	 * bundle; without it, minification put every post's sheet back in and each
	 * post got a bundle of its own again (#741).
	 *
	 * @param string $path Absolute path of a stylesheet linked from the page.
	 */
	public static function css_source( string $path ): ?string {
		$name = basename( $path );
		if ( ! isset( self::$css_sources[ $name ] ) ) {
			return null;
		}
		$dir = dirname( $path );
		$min = self::min_dir();
		if ( $dir !== $min ) {
			$real = realpath( $dir );
			if ( false === $real || realpath( $min ) !== $real ) {
				return null;
			}
		}
		return self::$css_sources[ $name ];
	}

	/**
	 * Fonts → "Show text while theme and plugin fonts load". Read once, so the
	 * manifest kind and the bytes built under it always agree.
	 *
	 * Combined CSS is not processed separately: with Minify CSS on, the
	 * combiner joins files this class already minified (and swapped), and
	 * with it off there is nothing minified to add swap to.
	 */
	private static function swap_font_display(): bool {
		if ( null === self::$swap_font_display ) {
			$fonts                   = Settings_Manager::get( 'fonts' );
			self::$swap_font_display = ! empty( $fonts['display_swap_in_css'] );
		}
		return self::$swap_font_display;
	}

	/** How many sources this process has minified. Tests and diagnostics. */
	public static function builds(): int {
		return self::$builds;
	}

	/** Can minified files be written this request? */
	public static function min_dir_writable(): bool {
		if ( null === self::$writable ) {
			$dir = self::min_dir();
			self::ensure_dir( $dir );
			self::$writable = is_dir( $dir ) && wp_is_writable( $dir );
		}
		return self::$writable;
	}

	/**
	 * Minify a source into min/<md5 of output>.<type> and return the key.
	 *
	 * The output is built in memory and published with an atomic rename, so a
	 * concurrent render never links a half-written file. When a file with the
	 * same content already exists nothing is written: same bytes, same name.
	 *
	 * @param string $source Absolute source path.
	 * @param string $type   'css' or 'js'.
	 * @return string|null|false Key; null when the source cannot be minified;
	 *                           false when the output could not be written.
	 */
	private static function build( string $source, string $type ) {
		++self::$builds;
		$minified = self::minify_to_string( $source, $type );
		if ( null === $minified ) {
			return null;
		}
		$key    = md5( $minified );
		$target = self::cache_path( $key, $type );
		// Checked by content, not presence: a purge can keep this file now, and
		// the rebuild it forces is the chance to replace a damaged copy.
		if ( file_exists( $target ) && md5_file( $target ) === $key ) {
			return $key;
		}
		return Asset_Combiner::publish_asset( $target, $minified ) ? $key : false;
	}

	/**
	 * Minified bytes of a source, or null on failure.
	 *
	 * @param string $source_path Absolute source path.
	 * @param string $type        'css' or 'js'.
	 */
	private static function minify_to_string( string $source_path, string $type ): ?string {
		if ( ! class_exists( '\\MatthiasMullie\\Minify\\CSS' ) ) {
			return null;
		}

		try {
			if ( 'css' === $type ) {
				// execute() with a path inside min/ rebases every relative
				// url(...) / @import against the minified file's location,
				// which is what minify( $target ) did before without writing.
				// Every output lives in the same directory, so any name there
				// rebases identically. Without the rebase a stylesheet moved
				// from e.g. .../font-awesome/css/all.css to
				// cache/xspeed/min/<key>.css keeps its original
				// url(../webfonts/…), which then resolves against the cache
				// dir and 404s (missing FontAwesome/eicons/WooCommerce fonts).
				// from_file() reads this stylesheet but not what it imports
				// or url()s, so a ../ path in the sheet stays a reference (#1138).
				$minified = (string) Css_Minifier::from_file( $source_path )->execute( self::min_dir() . '/rebase.css' );
				if ( '' === $minified ) {
					return null;
				}
				return self::swap_font_display() ? Font_Display::force_swap( $minified ) : $minified;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP_Filesystem requires admin context; minification runs on frontend page renders. Source already validated as readable by the caller.
			$source = file_get_contents( $source_path );
			if ( false === $source ) {
				return null;
			}
			// A script that finds its other files from its own URL must stay
			// at that URL; null keeps the original, recorded so it is not
			// read again until it changes. (#1089)
			if ( self::script_reads_own_location( $source ) ) {
				return null;
			}

			$minified = (string) Js_Minifier::from_file( $source_path )->minify();

			// Sanity check: paren/brace/bracket/backtick balance must be preserved.
			// matthiasmullie/minify can silently truncate mid-template-literal on
			// complex modern JS — bail rather than ship a broken file.
			if ( '' === $minified || ! self::balanced( $source, $minified ) ) {
				return null;
			}
			return $minified;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Does this script work out where its other files are from its own URL?
	 *
	 * A webpack 5 build with an automatic publicPath reads the running
	 * script's `currentScript.src` and loads its chunks next to it. Moved to
	 * cache/xspeed/min/ by Minify JS or Combine JS, it asked for those chunks
	 * there instead. BetterShield's 2FA setup requested min/qrcode.js, got
	 * HTML back, and showed no QR code. (#1089)
	 *
	 * Matched on the runtime, not on a plugin: webpack's own fallback error,
	 * a read of `currentScript…src`, or `import.meta.url`.
	 */
	public static function script_reads_own_location( string $code ): bool {
		if ( false !== strpos( $code, 'Automatic publicPath is not supported' ) || false !== strpos( $code, 'import.meta.url' ) ) {
			return true;
		}
		return 1 === preg_match( '/\bcurrentScript\b[^;]{0,80}?\.src\b/', $code );
	}

	/**
	 * script_reads_own_location() for a file, cached on disk.
	 *
	 * Combine JS asks this for every local script on an uncached render. The
	 * answer is kept in an Asset_Manifest entry that is validated by stat()
	 * alone, so a file is read again only when it changes.
	 *
	 * @param string $path Absolute path of a local script.
	 */
	public static function file_reads_own_location( string $path ): bool {
		$answer = Asset_Manifest::key_for(
			'js-location',
			$path,
			static function (): array {
				return array();
			},
			static function ( string $source ): ?string {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP_Filesystem requires admin context; this runs on frontend page renders. Caller resolved the path to a readable local script.
				$code = file_get_contents( $source );
				return ( is_string( $code ) && self::script_reads_own_location( $code ) ) ? 'yes' : null;
			}
		);
		return 'yes' === $answer;
	}

	/**
	 * Cheap structural sanity check between source + minified bodies.
	 *
	 * Counts paired-delimiter tokens (parens, braces, brackets, backticks)
	 * in each and bails when the counts disagree — matthiasmullie/minify
	 * has been observed to silently truncate inside template literals on
	 * complex modern JS (see commit history), shipping a body that LOOKS
	 * minified but is structurally broken and crashes the page at parse.
	 *
	 * Backticks are paired (open + close = same token), so the count
	 * itself must match exactly. Strings inside the source can contain
	 * literal `{` / `}` / `[` / `]` that throw off the count by the same
	 * amount in both bodies (since they survive minification as-is), so
	 * the equality check is robust to that noise.
	 */
	/**
	 * Minify the body of one captured inline block, or return it untouched.
	 *
	 * Only `<style>` and JavaScript `<script>` bodies are eligible:
	 *
	 *  - `<pre>` / `<textarea>` — whitespace is rendered, never touch it.
	 *  - `<script>` with a non-JS `type` — `application/ld+json`,
	 *    `text/template`, `text/x-handlebars` and anything unrecognised are
	 *    data or markup, not code. Minifying JSON-LD would corrupt structured
	 *    data; minifying a template would eat the markup it holds. An unknown
	 *    type is treated as non-JS on purpose: guessing wrong breaks the page,
	 *    while skipping only forgoes a few bytes.
	 *  - `<script src="...">` — the body is empty; the file path already goes
	 *    through rewrite_asset().
	 *
	 * Every result is checked with balanced(), the same structural guard the
	 * file path uses, so a body the library truncates is shipped as-is rather
	 * than broken. (#2)
	 *
	 * @param string $block Full matched tag, opening tag through closing tag.
	 * @param string $tag   Lowercased tag name.
	 * @return string Minified block, or $block unchanged.
	 */
	private static function minify_inline_block( string $block, string $tag ): string {
		if ( 'style' !== $tag && 'script' !== $tag ) {
			return $block; // pre / textarea — significant whitespace.
		}
		if ( ! class_exists( '\\MatthiasMullie\\Minify\\CSS' ) ) {
			return $block;
		}

		// Split into opening tag / body / closing tag. Anything that doesn't
		// match this shape isn't something we should be rewriting.
		if ( ! preg_match( '#^(<' . $tag . '\b[^>]*>)(.*)(</' . $tag . '\s*>)$#is', $block, $parts ) ) {
			return $block;
		}
		list( , $open, $body, $close ) = $parts;

		if ( '' === trim( $body ) ) {
			return $block;
		}

		// The tag asked to be left alone (data-no-optimize / data-no-minify —
		// the convention consent managers print on their config scripts). (#456)
		if ( Minify_Filters::tag_opts_out( $open ) ) {
			return $block;
		}

		// Refuse a body that is already structurally broken. balanced() only
		// compares source against minified, so it passes when BOTH are equally
		// unbalanced — `function x( {` minifies to `function x({`, same counts,
		// guard satisfied, broken code reformatted. Rewriting a body we can't
		// parse risks turning a page that happens to work into one that does
		// not, for no gain. (#2 AC: a syntactically broken block is left
		// untouched.)
		if ( ! self::self_consistent( $body ) ) {
			return $block;
		}

		if ( 'script' === $tag ) {
			// An external script has no body worth minifying.
			if ( preg_match( '#\bsrc\s*=#i', $open ) ) {
				return $block;
			}
			// No type, or an explicitly JavaScript type, is code. Everything
			// else is data/markup — see the docblock.
			$js_types = array(
				'text/javascript',
				'application/javascript',
				'application/ecmascript',
				'text/ecmascript',
				'module',
			);
			if ( preg_match( '#\btype\s*=\s*["\']?([^"\'\s>]+)#i', $open, $type_match ) ) {
				if ( ! in_array( strtolower( trim( $type_match[1] ) ), $js_types, true ) ) {
					return $block;
				}
			}
		}

		try {
			// An inline body is page content: from_text() never reads a file
			// it names, nor the body itself as a path (#1138).
			$minified = 'style' === $tag
				? Css_Minifier::from_text( $body )->minify()
				: Js_Minifier::from_text( $body )->minify();
		} catch ( \Throwable $e ) {
			return $block;
		}

		// A minifier that returns nothing for a non-empty body has failed, not
		// succeeded — shipping '' would silently delete the rule set.
		if ( ! is_string( $minified ) || '' === trim( $minified ) ) {
			return $block;
		}
		if ( ! self::balanced( $body, $minified ) ) {
			return $block;
		}

		// After the balance check: the inserted declaration adds no
		// delimiters, and a body that failed the check ships unchanged.
		if ( 'style' === $tag && self::swap_font_display() ) {
			$minified = Font_Display::force_swap( $minified );
		}

		return $open . $minified . $close;
	}

	/**
	 * Does a body's own paired delimiters balance?
	 *
	 * balanced() is a RELATIVE check — source against minified — so it cannot
	 * see input that was already broken: an unbalanced body minifies to an
	 * equally unbalanced one and the counts still agree. This is the absolute
	 * check, applied to the source alone before we touch it.
	 *
	 * Deliberately naive: it counts tokens without parsing, so a brace inside
	 * a string or comment skews it. That only ever makes it MORE conservative —
	 * a false negative skips minification, which costs bytes, while a false
	 * positive would ship broken code. (#2)
	 *
	 * @param string $body Inline block body.
	 */
	private static function self_consistent( string $body ): bool {
		$pairs = array(
			'{' => '}',
			'(' => ')',
			'[' => ']',
		);
		foreach ( $pairs as $open => $close ) {
			if ( substr_count( $body, $open ) !== substr_count( $body, $close ) ) {
				return false;
			}
		}
		// Backticks and quotes pair with themselves, so an odd count means an
		// unterminated literal.
		foreach ( array( '`' ) as $token ) {
			if ( 0 !== substr_count( $body, $token ) % 2 ) {
				return false;
			}
		}
		return true;
	}

	private static function balanced( string $source, string $minified ): bool {
		unset( $source );

		// Judge the OUTPUT, not the difference between input and output.
		//
		// This used to compare token counts across the pair, on the stated
		// assumption that "literal braces inside strings survive minification
		// unchanged, so they cancel out". Comments do not: stripping them is
		// the minifier's whole job, and every brace, bracket and backtick
		// inside one disappears with it. So any file whose comments contain a
		// delimiter — a commented-out block, a URL in a docblock, an SVG in a
		// note — failed the check and silently shipped unminified.
		//
		// It is not a rare shape. EmbedPress's front.js counts 372 braces
		// against 368, 61 brackets against 58 and 110 backticks against 102
		// purely from comment removal, so 67 KB shipped raw where 46 KB was
		// correct — and `node --check` confirms that rejected output parses
		// fine. A guard that refuses valid work is not conservative, it is
		// broken: it costs bytes on every request and reports nothing.
		//
		// What the guard is FOR still stands (#2): matthiasmullie/minify can
		// truncate inside a template literal on complex modern JS and return a
		// body that looks minified but is structurally broken. That failure is
		// visible in the output alone — an unterminated literal leaves an odd
		// backtick count and unmatched braces — which is exactly what
		// self_consistent() measures, without the false positives.
		return self::self_consistent( $minified );
	}

	/**
	 * Resolve a local asset URL to a filesystem path using a strict allowlist
	 * of "URL prefix → filesystem prefix" pairs registered with WordPress.
	 *
	 * We never assume `site_url()` maps to `ABSPATH` (the WordPress root can
	 * live above the document root in Bedrock-style installs, behind a proxy,
	 * or on multisite with mapped domains). Each branch resolves through a
	 * known WP API (plugins, themes, content, includes) and validates that
	 * `realpath()` of the result still lives under the expected base — so a
	 * crafted `..`-laden URL cannot escape into the filesystem.
	 *
	 * @param string $url Asset URL (may be protocol-relative or absolute).
	 * @return string|false Absolute filesystem path on success, false otherwise.
	 */
	private static function url_to_path( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}

		// Drop query string + fragment.
		$clean = strtok( $url, '?#' );

		// Normalise protocol-relative + scheme variants of the host so we
		// match regardless of whether the asset URL came in over http/https.
		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( 0 === strpos( $clean, '//' ) ) {
			$clean = 'https:' . $clean;
		}
		if ( $site_host ) {
			$asset_host = wp_parse_url( $clean, PHP_URL_HOST );
			if ( $asset_host && $asset_host !== $site_host ) {
				return false; // External asset — never touch.
			}
		}

		$candidates = array(
			array( plugins_url(),                  WP_PLUGIN_DIR ),
			array( get_stylesheet_directory_uri(), get_stylesheet_directory() ),
			array( get_template_directory_uri(),   get_template_directory() ),
			array( content_url(),                  WP_CONTENT_DIR ),
			array( includes_url(),                 ABSPATH . WPINC ),
		);

		// The host check above normalised the HOST but not the SCHEME, and the
		// prefix match below is a plain string compare — so an https asset URL
		// never matched an http base and the file silently shipped unminified.
		// That is not a corner case: WP_CONTENT_URL is derived from a stored
		// option, `plugins_url()` from another, and a site moved to https
		// without rewriting every row (or one behind a TLS-terminating proxy
		// where `is_ssl()` reads false) serves https pages off http-rooted
		// bases all day. Comparing scheme-less is the whole fix; the host
		// equality test already did the security work of refusing anything
		// off-site, and this runs after it.
		$strip_scheme = static function ( string $value ): string {
			return (string) preg_replace( '#^https?://#i', '//', $value );
		};
		$clean_match  = $strip_scheme( $clean );

		foreach ( $candidates as $pair ) {
			list( $url_base, $path_base ) = $pair;
			if ( ! $url_base || ! $path_base ) {
				continue;
			}
			$url_base  = rtrim( $url_base, '/' );
			$base_match = $strip_scheme( $url_base );
			if ( 0 !== strpos( $clean_match, $base_match . '/' ) && $clean_match !== $base_match ) {
				continue;
			}

			// Slice the scheme-less pair, not the original. `https://…` and
			// `http://…` differ by one byte, so an offset taken from the base
			// as written would cut one character short of (or past) the path
			// when the two schemes disagree — which is the case this fix
			// exists for.
			$relative  = ltrim( substr( $clean_match, strlen( $base_match ) ), '/' );
			$candidate = trailingslashit( $path_base ) . $relative;

			$real_base = realpath( $path_base );
			$real      = realpath( $candidate );
			if ( ! $real_base || ! $real ) {
				return false;
			}
			// Guard against `..`-traversal: resolved path must stay inside
			// the registered base.
			if ( 0 !== strpos( $real, $real_base ) ) {
				return false;
			}
			return $real;
		}

		return false;
	}

	private static function cache_path( $key, $type ) {
		return self::min_dir() . '/' . $key . '.' . $type;
	}

	private static function ensure_dir( $dir ) {
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
			Cache::write_silence( $dir );
		}
	}

	/**
	 * Invalidate every blog's asset manifests while keeping generated files.
	 *
	 * A render can hold an output URL before a purge starts, or publish a page
	 * after the HTML sweep. Deleting its output would break that page even on
	 * a site with no edge. Content-addressed files stay available; Cache_GC
	 * collects old outputs after checking their references. The purge stamp
	 * makes subsequent renders rebuild sources against the current generation.
	 *
	 * @param bool|null $complete Receives whether every invalidation write completed.
	 * @return int Confirmed manifest removals.
	 */
	public static function purge_minified( ?bool &$complete = null ) {
		$complete = true;
		$dir     = Asset_Manifest::root();
		$removed = self::rmtree_files( $dir, $complete );
		$stamped = self::bump_purge_stamp();
		$complete = $complete && $stamped;
		return $removed;
	}

	/**
	 * Delete every file under min/: outputs, combined files and manifests.
	 *
	 * Only for the one-time 1.5.1 upgrade step. Before #1138 a stylesheet
	 * could pull a server file such as wp-config.php into a minified output,
	 * and purge_minified() keeps outputs, so a leaked file stayed public after
	 * the fix. The caller must also purge every page that links these files.
	 *
	 * @param bool|null $complete Receives whether every file was removed.
	 * @return int Files removed.
	 */
	public static function delete_outputs( ?bool &$complete = null ): int {
		$complete = true;
		$dir      = rtrim( self::min_dir(), '/' );
		$removed  = self::rmtree_files( $dir, $complete );
		if ( is_dir( $dir ) ) {
			Cache::write_silence( $dir );
		}
		return $removed;
	}

	/**
	 * Delete one blog's manifests, leaving every output file in place.
	 *
	 * What a subsite's assets purge can safely do on a network whose blogs
	 * share min/: the next render of each source re-reads its bytes and
	 * rebuilds only if they changed, and no other blog's cached page loses a
	 * file it links. Outputs nothing links any more are left to Cache_GC.
	 *
	 * @param int $blog_id Blog whose manifests to drop.
	 * @param bool|null $complete Receives whether every manifest was removed.
	 * @return int Manifests removed.
	 */
	public static function purge_manifests( int $blog_id, ?bool &$complete = null ): int {
		$complete = true;
		$dir     = Asset_Manifest::dir( $blog_id );
		$removed = self::rmtree_files( $dir, $complete );
		@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort cleanup of our own cache subdir; WP_Filesystem is unavailable on the frontend purge path.
		$stamped = self::bump_purge_stamp( $blog_id );
		$complete = $complete && $stamped;
		return $removed;
	}

	/**
	 * Change the purge stamp before an assets purge sweeps any page.
	 *
	 * A render that read the old stamp then cannot store its page once the
	 * sweep has passed its URL: the write-time check sees the new stamp. The
	 * manifest removal bumps the stamp again afterwards.
	 *
	 * @param bool $network Invalidate every blog, not only the current one.
	 * @return bool Whether the stamp was written.
	 */
	public static function open_invalidation( bool $network ): bool {
		return self::bump_purge_stamp( is_multisite() && ! $network ? Asset_Manifest::blog_id() : null );
	}

	/** File holding the purge stamp. Network-wide, like min/ itself. */
	public static function purge_stamp_path( ?int $blog_id = null ): string {
		return rtrim( (string) XSPEED_CACHE_DIR, '/' ) . '/min-purge' . ( null === $blog_id ? '' : '-' . $blog_id ) . '.stamp';
	}

	/**
	 * Token that changes on every explicit network-wide asset invalidation.
	 *
	 * The page cache reads it when a render starts and again before storing
	 * the page. A different value means its manifest generation was invalidated
	 * in between, so the page is served but not cached.
	 *
	 * @return string '' when no asset invalidation has run.
	 */
	public static function purge_stamp(): string {
		$stamp = @file_get_contents( self::purge_stamp_path() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- absent until the first purge; tiny cache sidecar read on the front end, where WP_Filesystem is unavailable.
		$site = @file_get_contents( self::purge_stamp_path( Asset_Manifest::blog_id() ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a missing site stamp means no site-scoped purge yet.
		$stamp = is_string( $stamp ) ? trim( $stamp ) : '';
		return is_string( $site ) ? $stamp . ':' . trim( $site ) : $stamp;
	}

	/**
	 * Whether a retained bundle still needs rebuilding for this purge.
	 *
	 * Liveness touches cannot acknowledge a successful publication. The
	 * receipt survives requests and workers; a missing or unreadable receipt
	 * retries safely. Capture the generation before building so a purge
	 * during publication cannot be acknowledged by that older build.
	 */
	public static function predates_purge( string $file, ?string $generation = null ): bool {
		$generation = $generation ?? self::purge_stamp();
		if ( '' === $generation || ! file_exists( $file ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- frontend cache metadata; WP_Filesystem needs admin context.
		$receipt = @file_get_contents( $file . '.generation' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- missing receipt means rebuild.
		return $generation !== $receipt;
	}

	/** Acknowledge only a successful atomic output publication. */
	public static function record_rebuild( string $file, string $generation ): bool {
		return '' === $generation || Asset_Manifest::write_atomic( $file . '.generation', $generation );
	}

	/** Replace the purge stamp with a new random token. */
	private static function bump_purge_stamp( ?int $blog_id = null ): bool {
		$path = self::purge_stamp_path( $blog_id );
		if ( ! is_dir( dirname( $path ) ) ) {
			return true; // No cache tree exists yet.
		}
		return Asset_Manifest::write_atomic( $path, bin2hex( random_bytes( 8 ) ) );
	}

	/**
	 * Recursively delete every file under $dir (and the emptied
	 * subdirectories), keeping $dir itself. The previous glob('$dir/*')
	 * was non-recursive and no-ops on directories, so combined assets in
	 * min/combined/ were never cleared — a purge left a stale
	 * combined-<hash>.css the regenerated page no longer referenced.
	 * (FBS-83114 / FBS-83116)
	 */
	private static function rmtree_files( string $dir, bool &$complete ): int {
		$parent = $dir;
		while ( true ) {
			clearstatcache( true, $parent );
			if ( is_dir( $parent ) && '/' === DIRECTORY_SEPARATOR && ! is_executable( $parent ) ) {
				$complete = false;
				return 0;
			}
			$next = dirname( $parent );
			if ( $next === $parent ) { break; }
			$parent = $next;
		}
		if ( ! is_dir( $dir ) ) { return 0; }
		$removed = 0;
		$paths = glob( $dir . '/*' );
		if ( false === $paths || ! is_readable( $dir ) || ( '/' === DIRECTORY_SEPARATOR && ! is_executable( $dir ) ) ) {
			$complete = false;
			return 0;
		}
		foreach ( $paths as $path ) {
			if ( is_dir( $path ) ) {
				$removed += self::rmtree_files( $path, $complete );
				@rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort cleanup of our own cache subdir; WP_Filesystem is unavailable on the frontend purge path.
				continue;
			}
			wp_delete_file( $path );
			clearstatcache( true, $path );
			if ( file_exists( $path ) || is_link( $path ) ) { $complete = false; }
			else { ++$removed; }
		}
		return $removed;
	}
}
