<?php
/**
 * Lazy_Loader — rewrites img / iframe / video tags in rendered HTML to
 * add native `loading="lazy"` (or "eager" for above-the-fold) plus
 * `decoding="async"` on images. Also auto-adds missing width/height
 * attributes to prevent CLS.
 *
 * Why regex instead of DOMDocument:
 *   - DOMDocument forces a full HTML5 parse round trip per filter call;
 *     on a content-heavy post that's measurably slow. Regex over the
 *     specific tags is ~10× faster.
 *   - We don't need full DOM understanding — every rewrite is a tag-
 *     local attribute injection. Regex is sufficient + predictable.
 *   - Edge cases (img inside HTML comments, img in <script>) are rare
 *     in real post content; we leave those alone with a pre-pass that
 *     stubs out script / style / pre blocks before rewriting.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Lazy_Loader {

	/**
	 * In-process counter for above-the-fold skipping. Reset by
	 * process_html on every call so a fresh post starts at 0.
	 *
	 * @var int
	 */
	private static $image_counter = 0;

	/**
	 * The `src` and `srcset` of each <img> this request made eager only
	 * because it was one of the first images: never one that already had
	 * `loading="eager"`, and never one excluded or opted out. Kept in
	 * memory, not in the markup, so nothing of it can reach a served page.
	 * Measured loading reads it to tell this eager apart from an author's.
	 * (#822)
	 *
	 * @var array<string,array{src:string,srcset:string}>
	 */
	private static $budget_eager = array();

	/**
	 * Whether an image on this page already holds fetchpriority="high".
	 *
	 * One per page. Every eager image used to get it, so with eager_first_n
	 * at 3 an accordion's hidden images fetched at High alongside the
	 * render-blocking CSS and the real LCP image. (#558)
	 *
	 * @var bool
	 */
	private static $priority_claimed = false;

	/**
	 * Byte spans of markup that is hidden on arrival in the chunk the image
	 * pass is walking, and whether the current tag sits in one.
	 *
	 * @var array<int, array{0:int, 1:int}>
	 */
	private static $hidden_ranges = array();

	/** @var bool */
	private static $in_hidden = false;

	/**
	 * Whether a visible excluded image is still to come, so the eager budget
	 * must not take the high slot first.
	 *
	 * @var bool
	 */
	private static $priority_reserved = false;

	/**
	 * Eager budget for inline-style backgrounds. Separate from images: a
	 * hero is either an <img> or a background, and the passes run one after
	 * the other, so one shared counter would hand the budget to whichever
	 * pass runs first rather than to what sits first on the page.
	 *
	 * @var int
	 */
	private static $background_counter = 0;

	/**
	 * Settings cache (one read per request).
	 *
	 * @var array|null
	 */
	private static $opts = null;

	/**
	 * Per-URL dimension cache (md5(src) => [w,h] | 0 for known-failure),
	 * hydrated from the `xspeed_img_dims` transient once per request.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $src_dims_cache = null;

	/**
	 * True while a background pass is resolving dimensions.
	 *
	 * Front-end renders read the cache and never fetch; a warm pass is the
	 * one thing allowed to pay the network cost, because no visitor is
	 * waiting on it.
	 *
	 * @var bool
	 */
	private static $warming = false;

	/**
	 * Main entry point: take rendered HTML, return rewritten HTML.
	 * Pure function aside from the static counters.
	 */
	public static function process_html( string $html ): string {
		if ( '' === $html ) {
			return $html;
		}
		$opts = self::opts();

		// NOTE: the eager-load budget counter is NOT reset here. process_html
		// runs once per filter pass — the_content, post_thumbnail_html, and
		// once per get_avatar — so resetting per call let the featured image,
		// the first content image, AND every comment avatar each claim an
		// "eager" slot, defeating the budget. The counter is reset once per
		// page render via reset_state() on template_redirect, so it now
		// accumulates across all passes as intended. (FBS-82172 Bug 1)

		// Stub out <script>, <style>, <noscript>, <pre>, <code> blocks
		// so img tags embedded in them as text examples aren't
		// rewritten. Restore after pass.
		[ $work, $stubs ] = self::stub_safe_blocks( $html );

		// Tag matcher that respects quoted attribute values, so a ">" inside
		// an attribute (e.g. alt="a > b") doesn't end the match early and
		// corrupt the tag. Matches: double-quoted runs, single-quoted runs,
		// or any non-> char — repeated up to the real closing >.
		// (FBS-82172 Bug 3)
		$tag_re = static function ( string $name ): string {
			return '#<' . $name . '\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>#i';
		};

		if ( ! empty( $opts['lazy_images'] ) || ! empty( $opts['add_missing_dimensions'] ) ) {
			$work = self::apply_img_pass( $work, $tag_re( 'img' ), $opts );
		}
		if ( ! empty( $opts['lazy_iframes'] ) ) {
			$work = self::apply_pass( $work, $tag_re( 'iframe' ), array( __CLASS__, 'rewrite_iframe' ) );
		}
		// Every opening tag is a candidate, so skip the pass on content with
		// no url( at all, which is most of it.
		if ( ! empty( $opts['lazy_background_images'] ) && false !== stripos( $work, 'url(' ) ) {
			$work = self::apply_pass( $work, '#<[a-z][a-z0-9-]*\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>#i', array( __CLASS__, 'rewrite_background' ) );
		}
		// Facade runs AFTER the lazy pass, deliberately. The facade keeps the
		// original tag inside <noscript> as the JS-less fallback, and that
		// fallback should carry loading="lazy" too — running this first would
		// produce an eager iframe for exactly the visitors least able to
		// afford one.
		//
		// Unlike every other pass here, the facade REPLACES the element
		// rather than injecting attributes into its opening tag — so it has
		// to consume the whole element, `</iframe>` included. Matching the
		// opening tag alone orphaned the closing tag outside the injected
		// <noscript>, which broke nesting and swallowed sibling content in
		// real browsers. The body is tempered (`(?!</?iframe\b)`) so an
		// unclosed iframe can't make the match run on to a LATER embed's
		// closing tag and eat everything in between; an iframe with no
		// closing tag simply doesn't match and passes through untouched.
		if ( ! empty( $opts['video_facade'] ) ) {
			$work = self::apply_facade_pass(
				$work,
				'#(<iframe\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>)((?:(?!</?iframe\b).)*)</iframe\s*>#is',
				array( __CLASS__, 'rewrite_iframe_facade' )
			);
		}
		if ( ! empty( $opts['lazy_videos'] ) ) {
			$work = self::apply_pass( $work, $tag_re( 'video' ), array( __CLASS__, 'rewrite_video' ) );
			$work = self::apply_pass( $work, $tag_re( 'audio' ), array( __CLASS__, 'rewrite_audio' ) );
			// A page builder's video block renders no <video> server-side, so
			// the pass above sees nothing to rewrite. Note that such markup is
			// here anyway, so the restorer ships and can defer the element the
			// block's own script creates. (See detect_attribute_video().)
			self::detect_attribute_video( $work );
		}
		// Self-hosted <video> facade — after the lazy pass for the same
		// reason as the iframe facade above: the original element lands in
		// <noscript> as the JS-less fallback, and that copy should carry
		// preload="none" too. Same whole-element, tempered match so an
		// unclosed <video> passes through rather than eating siblings.
		if ( ! empty( $opts['video_facade'] ) ) {
			$work = self::apply_facade_pass(
				$work,
				'#(<video\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>)((?:(?!</?video\b).)*)</video\s*>#is',
				array( __CLASS__, 'rewrite_video_facade' )
			);
		}

		return self::restore_safe_blocks( $work, $stubs );
	}

	/**
	 * Hidden popup/lightbox templates a facade must never replace into.
	 *
	 * A lightbox plugin ships its player iframe in a hidden template div
	 * and moves that markup into the popup when clicked. Facading the
	 * template swaps its iframe for the play button, and the popup then
	 * opens around a button its own CSS only sizes for an iframe — a blank
	 * modal (found live: EmbedPress's "See it in action", an Essential
	 * Addons lightbox whose Magnific popup opened empty). The template
	 * iframe already carries loading="lazy" from the pass above, and a
	 * hidden lazy iframe never loads until shown — so skipping the facade
	 * here costs nothing on page load.
	 */
	private const POPUP_TEMPLATE_CLASSES = array(
		'eael-lightbox-popup-window', // Essential Addons lightbox template.
		'mfp-hide',                   // Magnific Popup inline template.
		'lity-hide',                  // Lity inline template.
	);

	/**
	 * A facade pass that leaves popup-template containers alone.
	 *
	 * Same PCRE-bail contract as apply_pass(). Ranges are byte spans in
	 * $html; PREG_OFFSET_CAPTURE offsets refer to the original subject, so
	 * earlier replacements never shift the comparison.
	 *
	 * @param callable $callback Rewrite callback taking plain string matches.
	 */
	private static function apply_facade_pass( string $html, string $pattern, callable $callback ): string {
		$ranges = self::popup_template_ranges( $html );
		if ( empty( $ranges ) ) {
			return self::apply_pass( $html, $pattern, $callback );
		}

		$result = preg_replace_callback(
			$pattern,
			static function ( array $m ) use ( $callback, $ranges ): string {
				$offset = (int) $m[0][1];
				foreach ( $ranges as $range ) {
					if ( $offset >= $range[0] && $offset < $range[1] ) {
						return (string) $m[0][0]; // Inside a template: untouched.
					}
				}
				return (string) call_user_func(
					$callback,
					array_map( static fn( $group ): string => (string) $group[0], $m )
				);
			},
			$html,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);

		return is_string( $result ) ? $result : $html;
	}

	/**
	 * Byte spans of every popup-template container in $html.
	 *
	 * The span is found by counting the container's own tag name to its
	 * balancing close — templates are plain nested divs, so a same-tag
	 * depth count is enough; a container whose close is never found is
	 * dropped rather than guessed at (its iframes stay facade-eligible,
	 * the pre-fix behavior).
	 *
	 * @return array<int, array{0:int, 1:int}>
	 */
	private static function popup_template_ranges( string $html ): array {
		/**
		 * Filter the class names marking a hidden popup/lightbox template
		 * whose contents the video facade must leave alone.
		 *
		 * @param string[] $classes
		 */
		$classes = (array) apply_filters( 'xspeed_video_facade_popup_classes', self::POPUP_TEMPLATE_CLASSES );
		$classes = array_values(
			array_filter(
				array_map( 'strval', $classes ),
				static fn( string $c ): bool => (bool) preg_match( '/^[A-Za-z0-9_-]+$/', $c )
			)
		);
		if ( empty( $classes ) ) {
			return array();
		}

		$pattern = '#<(div|section|span|aside)\b[^>]*\bclass\s*=\s*(["\'])[^"\']*(?<![A-Za-z0-9_-])(?:'
			. implode( '|', array_map( 'preg_quote', $classes ) )
			. ')(?![A-Za-z0-9_-])[^"\']*\2[^>]*>#i';
		if ( ! preg_match_all( $pattern, $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$ranges = array();
		foreach ( $m[0] as $i => $hit ) {
			$start = (int) $hit[1];
			$end   = self::same_tag_end( $html, $start, strtolower( (string) $m[1][ $i ][0] ) );
			if ( null !== $end ) {
				$ranges[] = array( $start, $end );
			}
		}
		return $ranges;
	}

	/**
	 * The offset just past the close tag balancing the open tag at $offset,
	 * counting only $tag's own opens and closes. Null when it never closes.
	 */
	private static function same_tag_end( string $html, int $offset, string $tag ): ?int {
		$depth  = 0;
		$cursor = $offset;
		$re     = '#<(/?)' . preg_quote( $tag, '#' ) . '\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>#i';
		while ( preg_match( $re, $html, $t, PREG_OFFSET_CAPTURE, $cursor ) ) {
			$cursor = (int) $t[0][1] + strlen( (string) $t[0][0] );
			if ( '' === $t[1][0] ) {
				++$depth;
			} elseif ( --$depth <= 0 ) {
				return $cursor;
			}
		}
		return null;
	}

	/**
	 * The <img> pass, which also knows which tags sit in hidden markup.
	 *
	 * Hidden spans are only worked out while eager slots remain: past the
	 * budget every image is lazy anyway, and the scan costs a pass per
	 * hidden container.
	 *
	 * @param array<string,mixed> $opts Lazy settings.
	 */
	private static function apply_img_pass( string $html, string $pattern, array $opts ): string {
		// Core picks one content image for fetchpriority="high" at priority
		// 12, before this pass. That pick is the page's, so ours stands down.
		if ( ! self::$priority_claimed && preg_match( '#<img\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*?(?<![-\w])fetchpriority\s*=\s*["\']?high\b#i', $html ) ) {
			self::$priority_claimed = true;
		}

		$budget = max( 0, (int) ( $opts['eager_first_n'] ?? 1 ) );
		self::$hidden_ranges = ( ! empty( $opts['lazy_images'] ) && ( self::$image_counter < $budget || ! empty( $opts['excluded_images'] ) ) )
			? self::hidden_ranges( $html )
			: array();

		// An image the user named in the exclusions is the hero they chose.
		// When the chunk holds a visible one, the eager budget leaves the high
		// slot to it rather than to an icon printed ahead of it.
		if ( ! self::$priority_claimed && ! self::$priority_reserved && ! empty( $opts['lazy_images'] ) && ! empty( $opts['excluded_images'] )
			&& preg_match_all( '#<img\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>#i', $html, $imgs, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $imgs[0] as $img ) {
				if ( ! self::is_excluded( (string) $img[0], $opts ) || self::tag_is_hidden( (string) $img[0], 'img' ) || self::offset_hidden( (int) $img[1] ) ) {
					continue;
				}
				self::$priority_reserved = true;
				break;
			}
		}

		if ( empty( self::$hidden_ranges ) ) {
			return self::apply_pass( $html, $pattern, array( __CLASS__, 'rewrite_img' ) );
		}

		$ranges = self::$hidden_ranges;
		$result = preg_replace_callback(
			$pattern,
			static function ( array $m ) use ( $ranges ): string {
				$offset          = (int) $m[0][1];
				self::$in_hidden = false;
				foreach ( $ranges as $range ) {
					if ( $offset >= $range[0] && $offset < $range[1] ) {
						self::$in_hidden = true;
						break;
					}
				}
				$out             = self::rewrite_img( array( (string) $m[0][0] ) );
				self::$in_hidden = false;
				return $out;
			},
			$html,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);
		self::$hidden_ranges = array();

		return is_string( $result ) ? $result : $html;
	}

	/** Whether a byte offset in the chunk being walked sits in hidden markup. */
	private static function offset_hidden( int $offset ): bool {
		foreach ( self::$hidden_ranges as $range ) {
			if ( $offset >= $range[0] && $offset < $range[1] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Byte spans of elements the markup itself hides: a closed <details>,
	 * the `hidden` attribute, or an inline `display:none`.
	 *
	 * Only what the tag says. Panels a stylesheet or script hides (most
	 * accordion and tab blocks) look visible from here.
	 *
	 * Pure. Resource_Hints_Processor runs it over the whole page, so an
	 * image the lazy pass kept out of the high slot doesn't get it back
	 * from the page-wide pass.
	 *
	 * @return array<int, array{0:int, 1:int}>
	 */
	public static function hidden_ranges( string $html ): array {
		if ( false === stripos( $html, '<details' ) && false === stripos( $html, 'hidden' ) && ! preg_match( '#display\s*:\s*none#i', $html ) ) {
			return array();
		}
		if ( ! preg_match_all( '#<([a-z][a-z0-9-]*)\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$ranges = array();
		$until  = -1;
		foreach ( $m[0] as $i => $hit ) {
			$start = (int) $hit[1];
			if ( $start < $until ) {
				continue; // Inside a span already found.
			}
			$tag  = (string) $hit[0];
			$name = strtolower( (string) $m[1][ $i ][0] );
			if ( 'img' === $name || ! self::tag_is_hidden( $tag, $name ) ) {
				continue;
			}
			$end = self::same_tag_end( $html, $start, $name );
			if ( null === $end ) {
				continue;
			}
			$until = $end;
			// A closed <details> still shows its own <summary>, the child
			// that opens it. A nested <details>' summary further in is not it.
			if ( 'details' === $name ) {
				$inner = $start + strlen( $tag );
				if ( preg_match( '#^\s*<summary\b.*?</summary\s*>#is', substr( $html, $inner, $end - $inner ), $sm ) ) {
					$start = $inner + strlen( (string) $sm[0] );
				}
			}
			$ranges[] = array( $start, $end );
		}
		return $ranges;
	}

	/** Pure: whether one opening tag hides its contents. */
	public static function tag_is_hidden( string $tag, string $name ): bool {
		// Most tags can be ruled out before blanking their values: the style
		// test needs `display`, and `hidden` in the attribute names needs
		// `hidden` in the tag or, once a value is blanked out of the middle
		// of the word, a start of it right before an `=`. A page has
		// hundreds of tags, so this check runs on each. (#1028)
		if ( 'details' !== $name && ! preg_match( '#hidden|display|h(?:i(?:d(?:de?)?)?)?=#i', $tag ) ) {
			return false;
		}
		// Attribute names only. Blanking the quoted values first keeps
		// class="is-hidden" and aria-hidden="true" from reading as `hidden`.
		$names = (string) preg_replace( '#=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#', '', $tag );
		if ( 'details' === $name ) {
			return ! preg_match( '#(?<![-\w])open(?![-\w])#i', $names );
		}
		if ( preg_match( '#\shidden(?![-\w])#i', $names ) ) {
			return true;
		}
		return preg_match( '#(?<![-\w])style\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', $tag, $style )
			&& preg_match( '#(?<![-\w])display\s*:\s*none#i', $style[1] );
	}

	/**
	 * Run one rewrite pass, keeping the input if PCRE bails.
	 *
	 * preg_replace_callback() returns null when it hits the backtrack or
	 * recursion limit — on a large page that would otherwise blank the
	 * whole document. Returning the untouched HTML costs the optimization
	 * for that request and nothing else.
	 *
	 * @param callable $callback Rewrite callback for one match.
	 */
	private static function apply_pass( string $html, string $pattern, callable $callback ): string {
		$result = preg_replace_callback( $pattern, $callback, $html );

		return is_string( $result ) ? $result : $html;
	}

	private static function rewrite_img( array $m ): string {
		$tag  = $m[0];
		$opts = self::opts();

		// Explicit skip flag, or matches an exclusion pattern: opt OUT of
		// LAZY-LOADING only. Dimension injection (CLS protection) still
		// applies — excluding an above-the-fold hero/logo from lazy-load is
		// exactly when you most want its width/height kept. Previously both
		// of these returned early, silently stripping dimensions too.
		// (FBS-82172 Bug 2)
		//
		// `fetchpriority="high"` joins that set: an image carrying it has been
		// declared the LCP element by whoever rendered it — WordPress core, the
		// theme, a page builder, or our own Resource_Hints_Processor. Lazy-
		// loading it contradicts that declaration, because the tag would then
		// tell the browser to fetch at top priority AND that it may defer the
		// fetch indefinitely. Browsers resolve that in favour of the deferral,
		// so the hero arrives late and any layout sized from it (a Kadence hero
		// row, for example) reflows when it finally paints — the "sometimes
		// broken, sometimes fine" symptom, because it depends on paint timing.
		// Treat the hint as authoritative and keep the image eager. (#269)
		$skip_lazy = false !== stripos( $tag, 'data-skip-lazy' )
			|| false !== stripos( $tag, 'data-no-lazy' )
			|| self::has_high_fetchpriority( $tag )
			|| self::is_excluded( $tag, $opts );

		$self_hidden = self::tag_is_hidden( $tag, 'img' );

		if ( $skip_lazy && ! empty( $opts['lazy_images'] ) ) {
			// An EXCLUDED image is one the user marked as above-the-fold (a
			// hero/logo) — the opposite of lazy. WordPress core adds
			// `loading="lazy"` to images by default (since 5.5), so merely
			// *skipping* our lazy pass would leave core's lazy attribute on
			// the LCP hero and tank LCP. Actively make it eager +
			// high-priority so an excluded hero loads immediately.
			$tag = self::set_attr( $tag, 'loading', 'eager' );
			// Still one high image per page: every excluded logo and
			// data-skip-lazy icon used to get it too. A data-skip-lazy icon
			// printed ahead of a reserved excluded hero leaves the slot to
			// the hero, as the eager budget does. (#558)
			$may_take = ! self::$priority_reserved || self::is_excluded( $tag, $opts );
			if ( ! self::$priority_claimed && ! self::$in_hidden && ! $self_hidden && $may_take ) {
				$tag = self::set_attr( $tag, 'fetchpriority', 'high', true );
			}
			if ( self::has_high_fetchpriority( $tag ) ) {
				self::$priority_claimed = true;
			}
			$tag = self::set_attr( $tag, 'decoding', 'async', true );
		} elseif ( ! empty( $opts['lazy_images'] ) && $self_hidden ) {
			// A display:none image (a tracking pixel, most often) is not above
			// the fold, so it must not take the hero's eager slot. Its loading
			// is left alone: a lazy display:none image never loads, and the
			// pixel would stop counting. (#558)
			$tag = self::set_attr( $tag, 'decoding', 'async', true );
		} elseif ( ! empty( $opts['lazy_images'] ) ) {
			// Above-the-fold skip: first N images get loading="eager"
			// instead of "lazy" so the LCP image isn't deferred. Only
			// non-excluded images consume the budget, and an image in
			// markup that is hidden on arrival is not above the fold. (#558)
			$is_above_fold = false;
			if ( ! self::$in_hidden ) {
				self::$image_counter++;
				$is_above_fold = self::$image_counter <= max( 0, (int) ( $opts['eager_first_n'] ?? 1 ) );
			}
			$was_eager = 'eager' === strtolower( trim( (string) self::read_attr( $tag, 'loading' ) ) );
			$tag       = self::set_attr( $tag, 'loading', $is_above_fold ? 'eager' : 'lazy' );
			if ( $is_above_fold && ! $was_eager ) {
				$image = array(
					'src'    => trim( (string) self::read_attr( $tag, 'src' ) ),
					'srcset' => trim( (string) self::read_attr( $tag, 'srcset' ) ),
				);
				self::$budget_eager[ $image['src'] . "\n" . $image['srcset'] ] = $image;
			}
			$tag = self::set_attr( $tag, 'decoding', 'async', true );
			// Only the first eager image gets high priority. The rest of the
			// eager budget skips lazy loading and no more: more than one
			// High image competes with the render-blocking CSS, and the LCP
			// is rarely the third image in the document. (#558)
			if ( $is_above_fold && ! self::$priority_claimed && ! self::$priority_reserved ) {
				$tag                    = self::set_attr( $tag, 'fetchpriority', 'high', true );
				self::$priority_claimed = true;
			}
		}

		if ( ! empty( $opts['add_missing_dimensions'] ) ) {
			$tag = self::ensure_dimensions( $tag );
		}

		return $tag;
	}

	/**
	 * The `src` and `srcset` of each <img> this request made eager only
	 * because it was one of the first images (see $budget_eager).
	 *
	 * @return array<int,array{src:string,srcset:string}>
	 */
	public static function budget_eager_images(): array {
		return array_values( self::$budget_eager );
	}

	/** Class that holds an element's background back until it nears the viewport. */
	public const LAZY_BG_CLASS = 'xspeed-lazy-bg';

	private static function rewrite_background( array $m ): string {
		$tag = $m[0];
		if ( false === stripos( $tag, 'url(' ) ) {
			return $tag;
		}
		if ( ! preg_match( '#\sstyle\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $tag, $sm ) ) {
			return $tag;
		}
		$style = html_entity_decode( isset( $sm[2] ) && '' !== $sm[2] ? $sm[2] : $sm[1], ENT_QUOTES );
		if ( ! self::has_deferrable_background( $style ) ) {
			return $tag;
		}
		$opts = self::opts();
		if ( false !== stripos( $tag, 'data-skip-lazy' )
			|| false !== stripos( $tag, 'data-no-lazy' )
			|| self::is_excluded( $tag, $opts ) ) {
			return $tag;
		}
		self::$background_counter++;
		if ( self::$background_counter <= max( 0, (int) ( $opts['eager_first_n'] ?? 1 ) ) ) {
			return $tag;
		}
		return self::add_class( $tag, self::LAZY_BG_CLASS );
	}

	/**
	 * Whether an inline style sets a background image we can hold back.
	 *
	 * The hold is a stylesheet rule with !important, which beats a normal
	 * inline declaration but loses to an inline !important one; those are
	 * left alone. data: URIs cost no request, so there is nothing to save.
	 */
	public static function has_deferrable_background( string $style ): bool {
		$found = false;
		foreach ( explode( ';', $style ) as $decl ) {
			if ( ! preg_match( '#^\s*background(?:-image)?\s*:(.*)$#is', $decl, $dm ) ) {
				continue;
			}
			$value = $dm[1];
			if ( false !== stripos( $value, '!important' ) ) {
				return false;
			}
			if ( preg_match( '#url\(\s*[\'"]?(?!data:)[^)\s\'"]#i', $value ) ) {
				$found = true;
			}
		}
		return $found;
	}

	private static function add_class( string $tag, string $class ): string {
		if ( preg_match( '#\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>=`]+))#i', $tag, $cm, PREG_OFFSET_CAPTURE ) ) {
			// An unquoted value (class=hero) is rewritten as a quoted one.
			// Adding a second class attribute would lose it: browsers keep
			// the first of two duplicates.
			if ( isset( $cm[3] ) && -1 !== $cm[3][1] ) {
				$group = $cm[3];
				return substr( $tag, 0, $group[1] ) . '"' . $group[0] . ' ' . $class . '"' . substr( $tag, $group[1] + strlen( $group[0] ) );
			}
			$group = isset( $cm[2] ) && -1 !== $cm[2][1] ? $cm[2] : $cm[1];
			$value = trim( $group[0] . ' ' . $class );
			return substr( $tag, 0, $group[1] ) . $value . substr( $tag, $group[1] + strlen( $group[0] ) );
		}
		return (string) preg_replace( '#^<([a-z][a-z0-9-]*)#i', '<$1 class="' . $class . '"', $tag, 1 );
	}

	/**
	 * Scoped to a class the script puts on <html>, so without JavaScript the
	 * rule never matches and every background loads normally.
	 */
	public static function background_style(): string {
		return '.xspeed-lazy-bg-js .' . self::LAZY_BG_CLASS . '{background-image:none!important}';
	}

	/**
	 * The MutationObserver is what keeps a background from staying blank:
	 * carousel clones, infinite scroll and builder re-renders insert
	 * elements carrying the class after DOMContentLoaded, and a one-time
	 * scan never saw them.
	 */
	public static function background_script(): string {
		return <<<'JS'
(function(d,w){var h=d.documentElement,C='xspeed-lazy-bg';h.className+=' xspeed-lazy-bg-js';
function show(el){el.classList.remove(C);}
var io='IntersectionObserver' in w?new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){show(e.target);io.unobserve(e.target);}});},{rootMargin:'300px 0px'}):null;
function watch(el){if(io)io.observe(el);else show(el);}
function scan(r){if(r.classList&&r.classList.contains(C))watch(r);if(r.querySelectorAll){var l=r.querySelectorAll('.'+C);for(var i=0;i<l.length;i++)watch(l[i]);}}
if('MutationObserver' in w)new MutationObserver(function(ms){for(var j=0;j<ms.length;j++){var a=ms[j].addedNodes;for(var i=0;i<a.length;i++)if(a[i].nodeType===1)scan(a[i]);}}).observe(h,{childList:true,subtree:true});
function run(){scan(d);}
if(d.readyState==='loading')d.addEventListener('DOMContentLoaded',run);else run();})(document,window);
JS;
	}

	private static function rewrite_iframe( array $m ): string {
		$tag = $m[0];
		if ( false !== stripos( $tag, 'data-skip-lazy' ) ) {
			return $tag;
		}
		if ( self::is_excluded( $tag, self::opts() ) ) {
			return $tag;
		}
		return self::set_attr( $tag, 'loading', 'lazy' );
	}

	/**
	 * Swap a recognised video embed for a click-to-play facade.
	 *
	 * Passes the element through untouched unless it is a provider we can
	 * build a facade for — an unknown iframe (a map, a form, a dashboard)
	 * must never be replaced by a play button.
	 *
	 * $m[0] is the WHOLE element (`<iframe …>…</iframe>`); $m[1] is just
	 * the opening tag. Attributes are read from the opening tag, but what
	 * goes into the <noscript> fallback — and what is returned on every
	 * bail-out path — is the whole element, so the closing tag is never
	 * left stranded outside it.
	 */
	private static function rewrite_iframe_facade( array $m ): string {
		$element = $m[0];
		$tag     = $m[1];

		if ( false !== stripos( $tag, 'data-skip-lazy' ) ) {
			return $element;
		}
		if ( self::is_excluded( $tag, self::opts() ) ) {
			return $element;
		}

		if ( ! preg_match( '#\bsrc\s*=\s*(["\'])(.*?)\1#i', $tag, $src_m ) ) {
			return $element;
		}
		$src = $src_m[2];

		$embed = Video_Facade::parse_embed( $src );
		if ( null === $embed ) {
			return $element;
		}

		$title = '';
		if ( preg_match( '#\btitle\s*=\s*(["\'])(.*?)\1#i', $tag, $title_m ) ) {
			$title = $title_m[2];
		}

		self::$facade_used = true;

		return Video_Facade::render( $element, $embed, $src, $title );
	}

	/** @var bool True once a facade has been rendered on this page. */
	private static $facade_used = false;

	/**
	 * True when this render produced at least one facade — the module uses
	 * it to decide whether the click handler is worth printing at all.
	 */
	public static function facade_used(): bool {
		return self::$facade_used;
	}

	private static function rewrite_video( array $m ): string {
		$tag = $m[0];
		// data-no-lazy is the other common opt-out spelling; the restorer
		// honours both for players that build their <video> from script.
		if ( false !== stripos( $tag, 'data-skip-lazy' ) || false !== stripos( $tag, 'data-no-lazy' ) ) {
			return $tag;
		}
		if ( self::is_excluded( $tag, self::opts() ) ) {
			return $tag;
		}
		/*
		 * An autoplaying video is the one case preload="none" cannot help:
		 * browsers fetch an autoplay source regardless of preload, because
		 * the author asked for it to start on its own. Setting the attribute
		 * would only make the markup lie about what happens.
		 *
		 * But "starts on its own" does not mean "must download before the
		 * visitor has scrolled anywhere near it". A page of nine autoplay
		 * demo clips pulled 44 MB on load and held the browser's loading
		 * indicator open for 33 s, while none of them were on screen.
		 *
		 * So defer the SOURCE and restore it when the element reaches the
		 * viewport, which is the first moment autoplay is meant to be
		 * visible anyway. The author's choice is honoured — the video still
		 * plays by itself — it simply costs nothing until it can be seen.
		 */
		if ( preg_match( '#\sautoplay(?=[\s/>=])#i', $tag ) ) {
			return self::defer_autoplay_source( $tag );
		}
		// HTML5 `<video>` doesn't support loading=lazy yet (Chromium
		// won't add it before there's broad support). What we CAN do
		// is set preload="none" so the browser doesn't pre-fetch the
		// video bytes until play is requested — that's the actual win
		// users want from "lazy-load videos".
		//
		// OVERRIDE an existing value rather than bailing on it: players
		// that ship preload="auto" or "metadata" (Elementor's video
		// widget, most block themes) are exactly the case this setting
		// exists for, and skipping them made it a no-op right where it
		// mattered. (#309 — a 924KB MP4 transferred in full on every run
		// with this setting on.)
		return self::set_attr( $tag, 'preload', 'none' );
	}

	/**
	 * Self-hosted <audio>: no download until the visitor presses play.
	 *
	 * The Audio block prints no preload attribute unless the author picks
	 * one, and browsers then fetch on page load. On a customer's article five
	 * below-the-fold players pulled ~94 KB of MP3 ahead of the LCP image, and
	 * preload="none" alone took simulated mobile LCP from 4.3 s to 3.7 s.
	 * (support #183664)
	 *
	 * Only a MISSING preload is filled in, unlike rewrite_video() above. A
	 * video player's preload="auto" is the player's default; on <audio> it is
	 * almost always the author's own choice in the block's Preload setting.
	 * Autoplay is skipped because browsers fetch it regardless of preload.
	 */
	private static function rewrite_audio( array $m ): string {
		$tag = $m[0];
		if ( false !== stripos( $tag, 'data-skip-lazy' ) || false !== stripos( $tag, 'data-no-lazy' ) ) {
			return $tag;
		}
		if ( self::is_excluded( $tag, self::opts() ) ) {
			return $tag;
		}
		if ( preg_match( '#\sautoplay(?=[\s/>=])#i', $tag ) ) {
			return $tag;
		}
		return self::set_attr( $tag, 'preload', 'none', true );
	}

	/**
	 * Swap a self-hosted <video> for the click-to-play facade.
	 *
	 * The easy case of the facade, not the hard one: no third-party player
	 * to defer, and the element usually already carries a real poster
	 * frame. Bails out — element returned untouched — whenever the facade
	 * would be worse than the video:
	 *
	 *   - `autoplay` is a deliberate author choice (a hero background); a
	 *     play button in its place changes the page, not just its weight.
	 *   - no `poster` means the facade renders as a blank black box, which
	 *     is worse than the preload="none" the lazy pass already applied.
	 *   - no resolvable source means there is nothing to play on click.
	 *
	 * $m[0] is the whole element, $m[1] the opening tag — same contract as
	 * rewrite_iframe_facade() above, and the same rule: every bail-out
	 * path returns the WHOLE element so the closing tag is never stranded.
	 */
	private static function rewrite_video_facade( array $m ): string {
		$element = $m[0];
		$tag     = $m[1];

		if ( false !== stripos( $tag, 'data-skip-lazy' ) ) {
			return $element;
		}
		// The lazy pass runs first and renames `autoplay` to
		// data-xspeed-autoplay when it defers the source, so check both.
		// Checking only the attribute turned every deferred autoplay video
		// with a poster (a Kadence row background, a hero) into a play
		// button.
		if ( preg_match( '#\s(?:data-xspeed-)?autoplay(?=[\s/>=])#i', $tag ) ) {
			return $element;
		}
		if ( self::is_excluded( $tag, self::opts() ) ) {
			return $element;
		}

		if ( ! preg_match( '#\bposter\s*=\s*(["\'])(.*?)\1#i', $tag, $poster_m ) || '' === trim( $poster_m[2] ) ) {
			return $element;
		}
		$poster = $poster_m[2];

		// Source: the src attribute, else the first <source src="…"> child.
		$src = '';
		if ( preg_match( '#\bsrc\s*=\s*(["\'])(.*?)\1#i', $tag, $src_m ) ) {
			$src = $src_m[2];
		} elseif ( preg_match( '#<source\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1#i', $m[2], $src_m ) ) {
			$src = $src_m[2];
		}
		if ( '' === trim( $src ) ) {
			return $element;
		}

		$title = '';
		if ( preg_match( '#\btitle\s*=\s*(["\'])(.*?)\1#i', $tag, $title_m ) ) {
			$title = $title_m[2];
		}

		self::$facade_used = true;

		return Video_Facade::render_native( $element, $src, $poster, $title );
	}

	/**
	 * Add an attribute to an opening tag if it isn't already present.
	 * Pass $only_if_missing=false to override an existing value (e.g.
	 * flipping loading="lazy" → "eager" on the first image).
	 */
	/**
	 * Hold an autoplay video's bytes until the element reaches the viewport.
	 *
	 * `preload="none"` is ignored for autoplay, so the only way to stop the
	 * download is to take the source away and give it back later. We move
	 * `src` to `data-xspeed-src` and drop `autoplay` — a `<video>` with no
	 * resolvable source fetches nothing — then the script below restores
	 * both when the element scrolls into view.
	 *
	 * Restoring `autoplay` rather than calling play() matters: play() from
	 * a non-user gesture is refused unless the video is muted, and returns
	 * a promise whose rejection most callers never handle. Setting the
	 * attribute lets the browser apply its own autoplay policy exactly as
	 * it would have on load.
	 *
	 * `<source>` children are handled too, since a video with multiple
	 * formats carries no `src` of its own.
	 *
	 * Marked with a data attribute rather than a class so a theme's CSS
	 * cannot accidentally select — or style away — the deferred state.
	 */
	private static function defer_autoplay_source( string $tag ): string {
		// Already processed (a second pass, or another plugin got there).
		if ( false !== stripos( $tag, 'data-xspeed-src' ) ) {
			return $tag;
		}

		// A background video waits for the visitor's first interaction, not
		// just the viewport. It is decoration, and on a hero it is in the
		// viewport at once, so the viewport rule loaded it immediately and its
		// first frame became the LCP. Held back, the hero text is the LCP and
		// the video starts on the first scroll, tap, key or mouse move.
		// Checked before autoplay is renamed below.
		if ( self::is_background_video_without_poster( $tag ) ) {
			/**
			 * Whether a background video waits for the first interaction.
			 *
			 * Return false to load it when it reaches the viewport instead,
			 * like any other autoplay video.
			 *
			 * @param bool   $wait Whether the video waits. Default true.
			 * @param string $tag  The <video> opening tag.
			 */
			if ( (bool) apply_filters( 'xspeed_lazy_background_video_waits_for_interaction', true, $tag ) ) {
				$tag = self::set_attr( $tag, 'data-xspeed-wait', 'interaction' );
			}
		}

		$deferred = false;

		// The element's own src, when it has one.
		// Built in a callback, never as preg_replace()'s replacement argument:
		// that argument reads `$1`, `\1` and `${1}` as backreferences, so a
		// src value carrying one would close the new attribute early and turn
		// the rest of the value into markup. esc_attr() escapes neither `$`
		// nor `\`.
		// Skip complete quoted values so src= text inside a title stays text.
		$src_pattern = '#(?:"[^"]*"|\'[^\']*\')(*SKIP)(*F)|(?<![-\w])src\s*=\s*(["\'])(.*?)\1#is';
		if ( preg_match( $src_pattern, $tag, $m ) && '' !== trim( $m[2] ) ) {
			$tag      = (string) preg_replace_callback(
				$src_pattern,
				static function ( array $src ): string {
					return 'data-xspeed-src="' . esc_attr( $src[2] ) . '"';
				},
				$tag,
				1
			);
			$deferred = true;
		}

		if ( ! $deferred ) {
			// No src of its own — the <source> children carry it, and those
			// are outside this opening tag. Mark the element so the script
			// knows to move them, and let it do the work in the DOM where
			// the children are actually reachable.
			$tag = self::set_attr( $tag, 'data-xspeed-defer-sources', '1' );
		}

		// Without this the browser starts fetching the moment a source is
		// restored, which is what we want — but it must not autoplay before
		// then, and it must not report itself as autoplaying meanwhile.
		// Consume an explicit boolean value too, so it cannot become loose markup.
		$tag = (string) preg_replace( '#(?:"[^"]*"|\'[^\']*\')(*SKIP)(*F)|\sautoplay(?=[\s/>=])(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?#i', ' data-xspeed-autoplay="1"', $tag, 1 );

		// preload="none" as well: belt and braces for the window between
		// parse and the observer attaching.
		$tag = self::set_attr( $tag, 'preload', 'none' );

		self::$deferred_autoplay = true;

		return $tag;
	}

	/**
	 * Whether a <video> opening tag is a decorative background with no poster.
	 *
	 * Autoplay, muted, looping and without controls is how every builder
	 * marks a background video: nobody watches it, it sits behind the hero
	 * text. With no poster, nothing paints in its box until the first frame
	 * decodes, so on a hero the video's first frame becomes the page's LCP.
	 * On the measured site that was a 5 MB MP4 and a 3.5–3.9 s mobile LCP,
	 * against 2.3 s with the video out of the way.
	 *
	 * Reads autoplay in both spellings: the author's `autoplay`, and the
	 * `data-xspeed-autoplay` the lazy pass leaves when it defers the source.
	 * Resource Hints sees the tag after that pass has run.
	 *
	 * @param string $tag A <video> opening tag.
	 */
	public static function is_background_video_without_poster( string $tag ): bool {
		$has = static function ( string $name ) use ( $tag ): bool {
			return (bool) preg_match( '#\s' . $name . '(?=[\s/>=])#i', $tag );
		};
		if ( ! $has( 'autoplay' ) && ! $has( 'data-xspeed-autoplay' ) ) {
			return false;
		}
		if ( ! $has( 'muted' ) || ! $has( 'loop' ) || $has( 'controls' ) ) {
			return false;
		}
		return ! preg_match( '#\sposter\s*=\s*(?:["\']\s*)?[^"\'\s>]#i', $tag );
	}

	/**
	 * Did this response defer at least one autoplay video? Gates the script
	 * so a page with no such video ships no extra bytes.
	 *
	 * @var bool
	 */
	private static $deferred_autoplay = false;

	/** Whether the viewport script needs to be injected into this response. */
	public static function needs_autoplay_script(): bool {
		return self::$deferred_autoplay || self::$has_deferred_video_markup;
	}

	/**
	 * Lower-case substrings that mean a page can end up with a <video>: the
	 * tag itself, a video file, or a player or builder block that builds one
	 * in script. Filterable through `xspeed_lazy_autoplay_markers`.
	 */
	public const AUTOPLAY_VIDEO_MARKERS = array(
		'<video',
		'.mp4',
		'.webm',
		'.m3u8',
		'.ogv',
		'.m4v',
		'.mov',
		"createelement('video'",
		'createelement("video"',
		'background_video',
		'bg-video',
		'video-bg',
		'wp-block-video',
		'elementor-video',
		'fusion-video',
		'et_pb_video',
		'brxe-video',
		'video-js',
		'plyr',
		'mejs-',
		'mediaelement',
		'jwplayer',
		'flowplayer',
		'presto-player',
		'wistia',
		'mux-player',
		'<media-',
	);

	/**
	 * The page with its <style> blocks taken out.
	 *
	 * Stylesheets name `.wp-block-video` and player classes on pages with no
	 * video (block themes inline core's block CSS), and CSS cannot build a
	 * <video>. Walked left to right rather than with one regex: a `<style>`
	 * written inside a script string would otherwise start a match that ran
	 * to the real `</style>` and hid every marker in between, and a single
	 * very large style block hit the regex backtrack limit.
	 *
	 * @param string $html Page HTML.
	 */
	private static function without_style_blocks( string $html ): string {
		$out = '';
		$pos = 0;
		$len = strlen( $html );
		while ( $pos < $len ) {
			$script = stripos( $html, '<script', $pos );
			$style  = stripos( $html, '<style', $pos );
			if ( false === $style ) {
				break;
			}
			if ( false !== $script && $script < $style ) {
				// Keep the script whole; a `<style>` in it is just text.
				$end  = stripos( $html, '</script>', $script );
				$stop = false === $end ? $len : $end + 9;
				$out .= substr( $html, $pos, $stop - $pos );
				$pos  = $stop;
				continue;
			}
			$end  = stripos( $html, '</style>', $style );
			$out .= substr( $html, $pos, $style - $pos );
			$pos  = false === $end ? $len : $end + 8;
		}
		return $out . substr( $html, $pos );
	}

	/**
	 * Remove the autoplay restorer from a page that cannot have a <video>.
	 *
	 * It prints in wp_head, before anything knows whether the page has a
	 * video, because it must be listening before a player's script sets a
	 * src. On a page with no video it was close to 4 KB of HTML and a
	 * document-wide MutationObserver for nothing (#646). The finished page
	 * is known here, so the script goes when neither the server pass
	 * deferred a video nor any marker of one is in the HTML. A missed
	 * marker costs one eagerly loaded video, never a broken one.
	 *
	 * @param string $html The finished page.
	 */
	public static function drop_unused_autoplay_script( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, 'xspeed-lazy-autoplay' ) || self::needs_autoplay_script() ) {
			return $html;
		}

		$rest = preg_replace( '#<script\b[^>]*\bid=(["\'])xspeed-lazy-autoplay\1[^>]*>.*?</script>\s*#is', '', $html, 1, $count );
		if ( ! is_string( $rest ) || 1 !== $count ) {
			return $html;
		}

		/**
		 * Filter: xspeed_lazy_autoplay_markers
		 *
		 * Substrings (matched without case) whose presence keeps the
		 * autoplay restorer on the page. Add one for a player that builds
		 * its <video> in script from markup none of the defaults match.
		 *
		 * @param string[] $markers Lower-case substrings.
		 */
		$markers = (array) apply_filters( 'xspeed_lazy_autoplay_markers', self::AUTOPLAY_VIDEO_MARKERS );
		$lower   = strtolower( self::without_style_blocks( $rest ) );
		$needed  = false;
		foreach ( $markers as $marker ) {
			$marker = strtolower( (string) $marker );
			if ( '' !== $marker && false !== strpos( $lower, $marker ) ) {
				$needed = true;
				break;
			}
		}

		/**
		 * Filter: xspeed_lazy_autoplay_script_needed
		 *
		 * Final say on keeping the autoplay restorer on this page.
		 *
		 * @param bool   $needed Whether a video marker was found.
		 * @param string $html   The finished page, script included.
		 */
		$needed = (bool) apply_filters( 'xspeed_lazy_autoplay_script_needed', $needed, $html );

		return $needed ? $html : $rest;
	}

	/**
	 * Page-builder video blocks that render NO <video> tag server-side.
	 *
	 * Essential Blocks' advanced-video, and widgets shaped like it, ship a
	 * plain <div> carrying the file URL in an attribute and let their own JS
	 * build the player after load. The PHP pass cannot rewrite what is not
	 * there, so a page of nine such blocks was completely untouched — which
	 * is exactly the 44 MB case this feature exists for.
	 *
	 * We deliberately do NOT rewrite those attributes. They belong to
	 * another plugin, whose script reads them on init; renaming one is how
	 * you get a player that silently never appears. Instead we note that
	 * such markup is present so the restorer ships, and let its
	 * MutationObserver catch the <video> the block creates — at which point
	 * it is an ordinary element we can defer like any other.
	 *
	 * @var bool
	 */
	private static $has_deferred_video_markup = false;

	/**
	 * Does this HTML carry a video URL in an attribute rather than a tag?
	 *
	 * Matched on the URL, not on any one plugin's attribute name: `data-url`
	 * is Essential Blocks, but `data-src`, `data-video-url` and others are
	 * equally common, and a rule keyed to one vendor would miss the rest.
	 */
	private static function detect_attribute_video( string $html ): void {
		if ( self::$has_deferred_video_markup ) {
			return;
		}
		if ( preg_match( '#\sdata-[\w-]+\s*=\s*(["\'])[^"\']*\.(?:mp4|webm|m4v|ogv|mov)(?:\?[^"\']*)?\1#i', $html ) ) {
			self::$has_deferred_video_markup = true;
		}
	}

	/**
	 * Restore the source when the video reaches the viewport.
	 *
	 * Dependency-free and tiny, matching Video_Facade::facade_script(). The
	 * rootMargin starts the fetch slightly before the element is visible so
	 * playback begins without a visible stall.
	 *
	 * @param bool $after_load Hold autoplay videos until `load` even when they
	 *                         are on screen from the start (video_after_load).
	 *                         A hero video otherwise starts downloading with
	 *                         the page and competes with everything the first
	 *                         paint needs; lab tools also count its bytes
	 *                         toward LCP because the request starts before it.
	 * @param string[] $excluded Excluded Images patterns. The server pass
	 *                         leaves a matching <video> alone, but it is still
	 *                         a video[autoplay] to adopt(), so the script has
	 *                         to know them too, and they are the only route
	 *                         for a video a player builds in script.
	 */
	public static function autoplay_script( bool $after_load = false, array $excluded = array() ): string {
		$script = <<<'JS'
(function(){
var S='video[data-xspeed-src],video[data-xspeed-defer-sources]';
var AL=0,Q=[],X=[];
// Autoplay the author asked for, whether the server pass has renamed it yet
// or not. A player that builds its video in script sets the real attribute.
function ap(v){return v.hasAttribute('autoplay')||v.hasAttribute('data-xspeed-autoplay');}
// Matched like the server pass: a case-insensitive substring of the opening
// tag, plus the source being set, which is not in the tag yet when a player
// assigns it.
function excl(v,val){
if(!X.length)return false;
var t=(v.outerHTML.split('>')[0]+' '+(val||'')).toLowerCase();
for(var i=0;i<X.length;i++){if(t.indexOf(X[i])>=0)return true;}
return false;
}

/*
 * Intercept the ASSIGNMENT, because observing the DOM is always too late.
 *
 * Measured on a live page: a builder's video player creates nine elements
 * and sets `src` BEFORE inserting them, so a MutationObserver watching for
 * insertions saw zero of them — and the browser had already begun fetching
 * by the time any observer could run. The order is: setAttribute('src'),
 * then setAttribute('preload','auto'), then insert. Only the first of those
 * matters, and it happens off-DOM.
 *
 * So wrap the two ways a source can be set on a media element and hold the
 * value instead of applying it. Nothing else can start a download: a
 * <video> with no resolvable source fetches nothing. The value is stored on
 * the element and handed back by go() when it reaches the viewport.
 *
 * Scoped to <video> only. <audio> is small and usually deliberate, and
 * touching it would change behaviour nobody complained about.
 */
try{
var VP=window.HTMLMediaElement&&HTMLMediaElement.prototype;
var SD=VP&&Object.getOwnPropertyDescriptor(VP,'src');
var hold=function(el,val){
if(el.tagName!=='VIDEO')return false;
if(el.getAttribute('data-xspeed-loaded'))return false; // released: let it through
if(!val)return false;
// blob: and data: point at bytes the page already holds, and a blob: URL is
// how a player attaches a MediaSource it feeds itself. Holding one saves no
// download and stalls the player before the stream opens (#1121).
if(/^\s*(?:blob|data):/i.test(String(val)))return false;
if(el.hasAttribute('data-skip-lazy')||el.hasAttribute('data-no-lazy')||excl(el,val))return false;
// Already on screen: a player is loading it because it is visible (#548).
if(el.isConnected&&near(el)&&!(AL&&document.readyState!=='complete'&&ap(el)))return false;
el.setAttribute('data-xspeed-src',String(val));
el.setAttribute('data-xspeed-adopted','1');
// Watch it here, from the element we hold. scan() looks it up with
// document.querySelectorAll, which never sees a <video> inside a player's
// shadow root, so the source stayed held and the video never played (#1121).
// An observer keeps a target it was given before the player inserts it.
watch(el);
return true;
};
if(SD&&SD.set){
Object.defineProperty(VP,'src',{configurable:true,enumerable:SD.enumerable,
get:function(){return SD.get.call(this);},
set:function(v){if(hold(this,v))return;return SD.set.call(this,v);}});
}
var SA=Element.prototype.setAttribute;
Element.prototype.setAttribute=function(n,v){
if(n==='src'&&hold(this,v))return;
// An eager preload on a held video would re-arm the fetch the moment a
// source comes back; keep it at none until we release it deliberately.
if(n==='preload'&&this.tagName==='VIDEO'&&this.getAttribute('data-xspeed-src')&&v!=='none')
return SA.call(this,'preload','none');
return SA.call(this,n,v);
};
}catch(e){}
function go(v){
if(v.getAttribute('data-xspeed-loaded'))return;
// video_after_load: an autoplay video that is on screen before `load` waits
// for it. readyState is already 'complete' inside the load handler, so the
// replay below goes straight through.
// A video built in script keeps its real autoplay attribute when hold()
// takes its source, so check both spellings.
if(AL&&document.readyState!=='complete'&&ap(v)){if(Q.indexOf(v)<0)Q.push(v);return;}
v.setAttribute('data-xspeed-loaded','1');
// A player that pressed play() while the source was held is left with
// paused=false. Restoring the source runs the media load algorithm, which
// aborts that play(), and the visitor had to press Play a second time. Read
// it before anything below resets it, and ask again at the end (#1121).
var pp=!v.paused;
var r=0,s=v.getAttribute('data-xspeed-src');
if(s){v.setAttribute('src',s);v.removeAttribute('data-xspeed-src');r=1;}
if(v.getAttribute('data-xspeed-defer-sources')){
var c=v.querySelectorAll('source[data-xspeed-src]');
for(var i=0;i<c.length;i++){c[i].setAttribute('src',c[i].getAttribute('data-xspeed-src'));c[i].removeAttribute('data-xspeed-src');r=1;}
v.removeAttribute('data-xspeed-defer-sources');
}

if(v.getAttribute('data-xspeed-autoplay')){v.setAttribute('autoplay','');v.removeAttribute('data-xspeed-autoplay');}
v.removeAttribute('preload');
// load() picks up the sources we just restored; without it a <video>
// that has already failed to resolve a source will not retry. Only when
// something was restored: a player that set its own src on the element
// meanwhile (Elementor's background video) is already fetching it, and
// load() would abort that request and start it again.
if(v.load&&(r||!v.getAttribute('src')))v.load();
if(pp&&r&&v.play){var q=v.play();if(q&&q.catch)q.catch(function(){});}
}
// A multi-format <video> carries no src of its own — the <source> children
// do, and those sit outside the opening tag PHP rewrote. Strip them here,
// as early as this script runs, then restore on intersect like the rest.
function strip(){
var d=document.querySelectorAll('video[data-xspeed-defer-sources]');
for(var i=0;i<d.length;i++){
if(d[i].getAttribute('data-xspeed-loaded'))continue;
var c=d[i].querySelectorAll('source[src]');
for(var j=0;j<c.length;j++){c[j].setAttribute('data-xspeed-src',c[j].getAttribute('src'));c[j].removeAttribute('src');}
if(c.length&&d[i].load)d[i].load();
}
}
// A page-builder block builds its <video> after load, so PHP never saw it
// and it arrives with a live src and autoplay already set. Defer it here,
// the same way the server would have, BEFORE the browser gets far into
// fetching it. Only autoplay videos: anything else is already covered by
// preload="none" and taking a source from a user-controlled player would
// break its own play button.
function adopt(){
// Any JS-built <video> that would fetch on sight — NOT just autoplay.
// Measured on a live page: a builder's video block creates nine elements
// with autoplay=false and preload="auto", so an autoplay-only selector
// skipped every one of them and 40 MB still downloaded. preload="auto" is
// the same eager-fetch instruction by another name, and the server pass
// would have rewritten it to "none" had the element existed in the HTML.
var a=document.querySelectorAll('video[autoplay]:not([data-xspeed-loaded]):not([data-xspeed-adopted]),video[preload="auto"]:not([data-xspeed-loaded]):not([data-xspeed-adopted]),video[preload="metadata"]:not([data-xspeed-loaded]):not([data-xspeed-adopted])');
for(var i=0;i<a.length;i++){
var v=a[i];
v.setAttribute('data-xspeed-adopted','1');
// The author's opt-outs and Excluded Images, same as the server pass.
if(v.hasAttribute('data-skip-lazy')||v.hasAttribute('data-no-lazy')||excl(v))continue;
// A visible video already in or near the viewport is being started because
// it is visible — a player with its own lazy loader sets autoplay or preload
// at exactly that moment (Essential Blocks 6.4.7+). Taking its source then
// aborted the request and rejected play(). Hold it only when the site asked
// for autoplay to wait until load and load has not happened yet. (#548)
if(near(v)&&!(AL&&document.readyState!=='complete'&&ap(v)))continue;
var auto=v.hasAttribute('autoplay');
var s=v.getAttribute('src');
if(s){v.setAttribute('data-xspeed-src',s);v.removeAttribute('src');}
var c=v.querySelectorAll('source[src]');
for(var j=0;j<c.length;j++){c[j].setAttribute('data-xspeed-src',c[j].getAttribute('src'));c[j].removeAttribute('src');}
if(c.length)v.setAttribute('data-xspeed-defer-sources','1');
// Only remember autoplay for the ones that actually had it — restoring it
// on a video the author left click-to-play would start playback nobody
// asked for.
if(auto){v.removeAttribute('autoplay');v.setAttribute('data-xspeed-autoplay','1');}
v.setAttribute('preload','none');
if(v.load)v.load();
// Watch it now, not on the next full scan: a page whose DOM never goes
// quiet (typed headings, counters, chat widgets) could otherwise keep a
// held video blank long after it scrolled into view. (#548)
watch(v);
}
}
// A background video (data-xspeed-wait) that reaches the viewport is parked
// here until the visitor first scrolls, taps, types or moves the mouse, then
// every parked one starts together. See defer_autoplay_source().
var I=false,P=[],E=['pointerdown','pointermove','touchstart','keydown','wheel','scroll'];
function interacted(){
if(I)return;I=true;
for(var i=0;i<E.length;i++)removeEventListener(E[i],interacted,true);
for(var j=0;j<P.length;j++)go(P[j]);
P=[];
}
for(var k=0;k<E.length;k++)addEventListener(E[k],interacted,{capture:true,passive:true});
function reach(v){if(!I&&v.getAttribute('data-xspeed-wait'))P.push(v);else go(v);}
// In or within 200px of the viewport, and laid out (a hidden popup's video
// measures 0x0 at the top of the page and must not count as visible).
function near(v){
var r=v.getBoundingClientRect();
if(!r.width&&!r.height)return false;
var h=window.innerHeight||document.documentElement.clientHeight;
return r.bottom>-200&&r.top<h+200;
}
// One observer for every held video, created on first use.
var o;
function io(){
if(o!==undefined)return o;
o=('IntersectionObserver'in window)?new IntersectionObserver(function(es){
for(var i=0;i<es.length;i++){if(es[i].isIntersecting){o.unobserve(es[i].target);reach(es[i].target);}}
},{rootMargin:'200px'}):null;
return o;
}
function watch(v){var ob=io();if(ob)ob.observe(v);else reach(v);}
function scan(){
strip();
adopt();
var v=document.querySelectorAll(S);
for(var j=0;j<v.length;j++)watch(v[j]);
}
if(document.readyState!=='loading')scan();else document.addEventListener('DOMContentLoaded',scan);
// Players that build their <video> after load (page-builder video blocks)
// must be caught the INSTANT the element lands. A timer loses the race: the
// browser begins fetching as soon as a src is set. adopt() is idempotent and
// cheap (one guarded querySelectorAll), so run it synchronously on every
// mutation. The fuller scan is THROTTLED, not debounced: a debounce reset by
// every mutation never fired on a page that keeps changing. (#548)
if(window.MutationObserver){
var t=0;
new MutationObserver(function(){
adopt();
if(!t)t=setTimeout(function(){t=0;scan();},200);
}).observe(document.documentElement,{childList:true,subtree:true});
}
if(AL)window.addEventListener('load',function(){
var d=0;function rel(){if(d)return;d=1;var q=Q;Q=[];for(var i=0;i<q.length;i++)go(q[i]);}
if(window.requestAnimationFrame)requestAnimationFrame(function(){requestAnimationFrame(rel);});
setTimeout(rel,1500);
});
})();
JS;
		$patterns = array();
		foreach ( $excluded as $pattern ) {
			$pattern = strtolower( trim( (string) $pattern ) );
			if ( '' !== $pattern ) {
				$patterns[] = $pattern;
			}
		}
		$vars = 'var AL=' . ( $after_load ? '1' : '0' ) . ',Q=[],X=' . wp_json_encode( array_values( array_unique( $patterns ) ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';';
		return str_replace( 'var AL=0,Q=[],X=[];', $vars, $script );
	}

	/**
	 * The decoded value of one attribute, quoted or not, or null when the
	 * tag does not carry it. Matched as set_attr() matches it.
	 */
	private static function read_attr( string $tag, string $name ): ?string {
		$pattern = '#(?:"[^"]*"|\'[^\']*\')(*SKIP)(*F)|(?<![-\w])' . preg_quote( $name, '#' ) . '\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i';
		if ( ! preg_match( $pattern, $tag, $m ) ) {
			return null;
		}
		$value = $m[1];
		if ( '' !== $value && ( '"' === $value[0] || "'" === $value[0] ) ) {
			$value = substr( $value, 1, -1 );
		}
		return html_entity_decode( $value, ENT_QUOTES );
	}

	private static function set_attr( string $tag, string $name, string $value, bool $only_if_missing = false ): string {
		// Lookbehind, not `\b`: writing `width` onto a tag carrying
		// `data-width="800"` matched the DATA attribute and rewrote it to the
		// file's intrinsic size — corrupting a slider's own configuration and
		// leaving the tag with no real width at all. (#333 review round 3)
		// Matching inside another value can turn its remaining text into live attributes.
		$pattern = '#(?:"[^"]*"|\'[^\']*\')(*SKIP)(*F)|(?<![-\w])' . preg_quote( $name, '#' ) . '\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i';
		if ( preg_match( $pattern, $tag ) ) {
			if ( $only_if_missing ) {
				return $tag;
			}
			// A callback, so the value is never read as a replacement template
			// (see defer_autoplay_source()). Every caller passes a fixed value
			// today; this keeps a future one from reopening the same hole.
			return (string) preg_replace_callback(
				$pattern,
				static function () use ( $name, $value ): string {
					return $name . '="' . $value . '"';
				},
				$tag,
				1
			);
		}
		// Inject before the closing > (preserving self-closing `/>` if present).
		if ( preg_match( '#(/?>)$#', $tag, $m ) ) {
			$close = $m[1];
			return substr( $tag, 0, -strlen( $close ) ) . ' ' . $name . '="' . $value . '"' . $close;
		}
		return $tag;
	}

	/**
	 * Attempt to fill in missing width / height from either an attached
	 * media library record (when class="wp-image-N") or from the local
	 * filesystem when src points at the uploads dir. Skip when we can't
	 * resolve cheaply — never block the request on a remote getimagesize.
	 */
	private static function ensure_dimensions( string $tag ): string {
		// `\b` sits between `-` and `w`, so a bare `\bwidth=` also matched
		// `data-width=` — a slider's own metadata, not a rendered dimension.
		// The tag then looked half-sized: apply_dimensions() derived the other
		// dimension from the ratio and wrote ONLY that, so a tag carrying
		// `data-width="800"` came out with `height="533"` and no width and
		// laid out at 41x30. Harmless while the URL never resolved; this
		// branch made it resolve, which is what exposed it. Half a pair is
		// worse than none, as the docblock below already says.
		// (#333 review round 3, issue 2)
		$has_w = (bool) preg_match( '#(?<![-\w])width\s*=#i', $tag );
		$has_h = (bool) preg_match( '#(?<![-\w])height\s*=#i', $tag );
		if ( $has_w && $has_h ) {
			return $tag;
		}

		// Try wp-image-<id> class first (cheapest path; one DB-cached
		// get_post_meta call).
		if ( preg_match( '#\bclass\s*=\s*["\']([^"\']*)["\']#i', $tag, $cm ) && preg_match( '#wp-image-(\d+)#i', $cm[1], $idm ) ) {
			$dims = self::dimensions_for_attachment( (int) $idm[1] );
			if ( $dims ) {
				return self::apply_dimensions( $tag, $dims, $has_w, $has_h );
			}
		}

		// No wp-image-N class — page-builder markup (Essential Blocks and
		// friends) never emits it, which is why the setting silently failed
		// on those images (issue #37). Resolve from the src instead, but only
		// when the tag doesn't already tell us it renders at some other size:
		// stamping the intrinsic file size onto a responsive or CSS-sized
		// image would CREATE the layout shift this feature exists to remove.
		if ( ! self::has_constrained_render( $tag ) ) {
			$url = self::resolvable_image_url( $tag );
			if ( '' !== $url ) {
				$dims = self::dimensions_for_src( $url );
				if ( $dims ) {
					return self::apply_dimensions( $tag, $dims, $has_w, $has_h );
				}
			}
		}

		// Couldn't resolve. Leave the tag alone — better no dimensions
		// than wrong ones.
		return $tag;
	}

	/**
	 * The URL to measure an image by: its real `src`, or the lazy-loading
	 * attribute holding the URL when `src` is absent or a placeholder.
	 *
	 * Page-builder sliders (Essential Blocks among them) ship the image with
	 * NO `src` at all — the URL lives in `data-lazy`, and their own JS moves
	 * it across at runtime. Resolving only from `src` left every one of those
	 * images without dimensions (issue #328, the miss that #37 did not cover:
	 * that one was about the missing `wp-image-N` class, this one is about the
	 * URL not being in `src` in the first place).
	 *
	 * A placeholder `src` — a data: URI or the 1x1 spacer GIF these libraries
	 * use — is treated as absent: measuring it would stamp the spacer's size
	 * onto the tag and CREATE a layout shift.
	 *
	 * Note the explicit `(?<![-\w])src` boundary. `\bsrc=` also matches the
	 * tail of `data-src=` and `data-lazy-src=` (a hyphen is a non-word
	 * character, so `\b` sits between `-` and `s`), which is why those two
	 * attributes happened to work before this method existed while `data-lazy`
	 * and `data-original` did not. Relying on that accident meant the URL a
	 * tag was measured by depended on how its attribute was spelled.
	 *
	 * Pure — unit-tested — EXCEPT when `$may_measure` is true and every
	 * candidate was refused by name, which is the one branch that touches the
	 * filesystem. Callers that are themselves arranging a measurement pass
	 * false; see the note at that branch.
	 *
	 * @param string $tag         The <img> tag.
	 * @param bool   $may_measure Whether a name-refused URL may be settled by
	 *                            reading the file. False for the warm-up
	 *                            collector, which would otherwise deadlock.
	 */
	public static function resolvable_image_url( string $tag, bool $may_measure = true ): string {
		$src       = '';
		$named_out = '';
		if ( preg_match( '#(?<![-\w])src\s*=\s*["\']([^"\']+)["\']#i', $tag, $m ) ) {
			$src = trim( $m[1] );
			if ( '' !== $src && ! self::is_placeholder_src( $src ) ) {
				return $src;
			}
		}

		foreach ( array( 'data-lazy', 'data-src', 'data-lazy-src', 'data-original' ) as $attr ) {
			// Anchor with a negative lookbehind, not `\b` and not
			// whitespace. `\b` sits between `-` and `d`, so a bare
			// `\bdata-src=` also matched the TAIL of `x-data-src=` and took
			// the wrong image's URL — worse than no size, because it reserves
			// a wrongly shaped box and CAUSES the shift.
			//
			// Requiring whitespace instead was my first fix and it was wrong:
			// attributes are not always separated by one (`alt="31"srcset=`
			// is valid), so that anchor silently stopped matching and handed
			// back a size for a tag the guard should have skipped. The
			// lookbehind rejects the same prefixed decoys without depending on
			// spacing, and is what `src` already uses two methods below.
			// (#333 review rounds 2 and 3, issue 1)
			if ( preg_match( '#(?<![-\w])' . preg_quote( $attr, '#' ) . '\s*=\s*["\']([^"\']+)["\']#i', $tag, $m ) ) {
				$url = trim( $m[1] );
				if ( '' === $url ) {
					continue;
				}
				if ( ! self::is_placeholder_src( $url ) ) {
					return $url;
				}
				// Refused on its NAME. Remember it — if nothing else in the
				// tag resolves, the file itself gets the final say below.
				if ( '' === $named_out ) {
					$named_out = $url;
				}
			}
		}

		// Every candidate was refused on its NAME alone. A name is a guess;
		// the file is the fact. Someone who uploads a photograph called
		// `placeholder.jpg` — an entirely ordinary thing to find in a media
		// library — got no dimensions at all, and neither did any of the
		// copies WordPress generates from it, so the layout shift this
		// feature removes came straight back for those images with nothing on
		// screen to explain why. (#333 review round 2, issue 1)
		//
		// Only reached when nothing else in the tag resolved, so the cost is a
		// lookup that was about to be skipped entirely, never an extra one.
		// A genuine stand-in fails this test on its own merits: a data: URI
		// never gets here, and a 1x1 spacer measures 1x1.
		//
		// The lazy attribute is preferred over `src`, matching the order
		// above: when a tag carries both, the lazy one names the real image
		// and `src` holds the stand-in.
		// The warm-up collector passes false here, and must. Deciding this by
		// MEASURING is circular for the caller whose whole job is to arrange
		// the measurement: remote lookups are gated off until `$warming` is
		// true, `$warming` only becomes true inside warm_dimensions(), and
		// warm_dimensions() is never reached because this returned ''. A
		// remote `placeholder.jpg` — a real photograph on a CDN — was warmable
		// before this branch and stopped being, with a failure cached against
		// it for good measure. The collector takes the URL the tag offers and
		// lets warm_dimensions() be the thing that decides.
		// (#333 review round 3, issue 3)
		if ( ! $may_measure ) {
			return '' !== $named_out ? $named_out : $src;
		}

		foreach ( array( $named_out, $src ) as $candidate ) {
			if ( '' !== $candidate && self::is_real_image( $candidate ) ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * Does this URL resolve to something too big to be a lazy-load stand-in?
	 *
	 * The stand-ins this guards against are 1x1 spacers and inline data: URIs.
	 * Anything with real extent is a real image, whatever it is called — which
	 * is what lets a photograph named `placeholder.jpg` keep its dimensions
	 * while `spacer.gif` still loses them.
	 *
	 * Deliberately conservative: an unresolvable URL returns false, so the
	 * name-based verdict stands and the tag is left alone. Better no
	 * dimensions than wrong ones. Uses the same resolver (and therefore the
	 * same cache) as the normal path, so this costs no extra lookup.
	 */
	private static function is_real_image( string $src ): bool {
		$dims = self::dimensions_for_src( $src );
		if ( ! is_array( $dims ) ) {
			return false;
		}
		// Indexed [ width, height ] — the shape apply_dimensions() consumes.
		$w = isset( $dims[0] ) ? (int) $dims[0] : 0;
		$h = isset( $dims[1] ) ? (int) $dims[1] : 0;

		// A few pixels either way is still a spacer — some libraries ship a
		// 2x2 or 4x4 rather than a true 1x1. Anything above that has extent a
		// stand-in does not.
		return $w > 4 && $h > 4;
	}

	/**
	 * True for the stand-in a lazy-loader parks in `src` until its JS swaps
	 * the real URL in: an inline data: URI, or a `spacer`/`blank`/`placeholder`
	 * asset. Measuring one of these would stamp the spacer's dimensions onto
	 * the tag. Pure — unit-tested.
	 *
	 * Matched on the WHOLE filename stem, not a word inside it. A word-boundary
	 * search anywhere in the last segment caught every real image whose name
	 * merely contains one of these ordinary words — `blank-space-cover.png`,
	 * `placeholder-portrait.png`, `spacer-hero-banner.jpg` — and silently
	 * stopped sizing them, which brings back the very layout shift this
	 * feature exists to prevent, with nothing on screen to explain it
	 * (#333 review, issue 1).
	 *
	 * A real stand-in is named for what it is and nothing else: `blank.gif`,
	 * `spacer.png`, `lazy-loader.svg`, optionally with a dimension or version
	 * suffix (`blank-1x1.gif`, `spacer@2x.png`). A descriptive tail is what
	 * separates a photograph from a spacer, so the tail is what decides.
	 */
	public static function is_placeholder_src( string $src ): bool {
		if ( 0 === stripos( $src, 'data:' ) ) {
			return true;
		}

		// Last path segment, without the query string or fragment —
		// `?v=placeholder` is a cache-buster on a real image, not a name.
		// Plain string work on purpose: this method is pure and unit-tested
		// with no WordPress loaded, so wp_parse_url() is not available.
		$path = strtok( $src, '?#' );
		if ( ! is_string( $path ) || '' === $path ) {
			$path = $src;
		}
		$name = strtolower( basename( $path ) );

		// Drop the extension, then any trailing dimension/DPR/version marker.
		$stem = preg_replace( '#\.[a-z0-9]+$#', '', $name );
		$stem = (string) preg_replace( '#[-_@]?(?:\d+x\d+|\d+x|x\d+|v\d+|\d+)$#', '', (string) $stem );
		$stem = trim( $stem, '-_.' );

		return 1 === preg_match( '#^(?:spacer|blank|placeholder|lazy-?loader|transparent|pixel|dummy)$#', $stem );
	}

	/**
	 * True when the tag already declares itself the LCP image via
	 * `fetchpriority="high"`.
	 *
	 * Only "high" counts. `fetchpriority="low"` and `="auto"` say the opposite
	 * (or nothing), and an image marked low-priority is a perfectly good
	 * lazy-load candidate. Pure — unit-tested.
	 */
	public static function has_high_fetchpriority( string $tag ): bool {
		return 1 === preg_match( '#\bfetchpriority\s*=\s*["\']?high\b#i', $tag );
	}

	/**
	 * True when the tag says it renders at a size other than the file's
	 * intrinsic one — a `srcset`/`sizes` pair (the browser picks a
	 * candidate) or an inline width/height style.
	 *
	 * Only guards the src-suffix fallback. The `wp-image-N` path stays
	 * unguarded: attachment metadata is authoritative, and WordPress'
	 * own `wp_filter_content_tags()` adds dimensions to responsive
	 * images the same way. Pure — unit-tested.
	 */
	public static function has_constrained_render( string $tag ): bool {
		// `\b` sits between `-` and `s`, so a bare \bsrcset also matched
		// `data-srcset` — a lazy attribute the browser has NOT applied yet.
		// That made an unset attribute suppress dimensions on exactly the
		// slider images this feature exists to size, for the same
		// accidental-text-match reason the URL lookup moved away from
		// (#333 review, issue 3).
		//
		// The anchor is a negative lookbehind rather than "start or
		// whitespace": HTML does not require a space between attributes, so
		// `alt="31"srcset="..."` slipped past a whitespace anchor and this
		// guard stopped firing — the tag then got the file's intrinsic size
		// stamped on it while the browser rendered a differently-shaped
		// srcset candidate. (#333 review round 3, issue 1)
		if ( preg_match( '#(?<![-\w])(?:srcset|sizes)\s*=#i', $tag ) ) {
			return true;
		}
		if ( preg_match( '#\bstyle\s*=\s*["\']([^"\']*)["\']#i', $tag, $m ) ) {
			// width/height in the inline style wins over the attribute, so
			// the file's intrinsic size would disagree with the layout.
			return 1 === preg_match( '#(?:^|;)\s*(?:max-)?(?:width|height)\s*:#i', $m[1] );
		}
		return false;
	}

	/** @param int[] $dims [width, height]. */
	private static function apply_dimensions( string $tag, array $dims, bool $has_w, bool $has_h ): string {
		// One dimension already present: derive the other from the file's
		// real aspect ratio rather than stamping its intrinsic size.
		//
		// A tag that says width="300" on a 1200x800 file renders 300x200. If
		// we wrote height="800" the browser would reserve a box two and a
		// half times too tall, then snap when the image painted — CREATING
		// the shift this feature exists to remove. Scaling keeps the reserved
		// box the shape the image will actually be.
		if ( $has_w !== $has_h ) {
			if ( $dims[0] <= 0 || $dims[1] <= 0 ) {
				return $tag;
			}
			$from     = $has_w ? 'width' : 'height';
			$declared = self::attr_int( $tag, $from );
			// A declared value we cannot read in pixels (`50%`, `auto`) means
			// we do not know the rendered size, so there is no ratio to scale
			// from. Stamping the intrinsic size here is exactly the bug this
			// branch exists to avoid, so the tag is left alone.
			if ( $declared <= 0 ) {
				return $tag;
			}
			if ( $has_w ) {
				$height = (int) round( $dims[1] * $declared / $dims[0] );
				return $height > 0 ? self::set_attr( $tag, 'height', (string) $height ) : $tag;
			}
			$width = (int) round( $dims[0] * $declared / $dims[1] );
			return $width > 0 ? self::set_attr( $tag, 'width', (string) $width ) : $tag;
		}

		// A header that reported 0 for either side is not a measurement. Half
		// a dimension pair is worse than none: the browser reserves a box of
		// the wrong shape and still shifts when the real image lands.
		if ( $dims[0] <= 0 || $dims[1] <= 0 ) {
			return $tag;
		}

		if ( ! $has_w ) {
			$tag = self::set_attr( $tag, 'width', (string) $dims[0] );
		}
		if ( ! $has_h ) {
			$tag = self::set_attr( $tag, 'height', (string) $dims[1] );
		}
		return $tag;
	}

	/**
	 * Read one numeric attribute off a tag.
	 *
	 * Returns 0 for anything that is not a plain number — `width="50%"` and
	 * `width="auto"` are CSS-ish values whose pixel size we do not know, and
	 * scaling from them would invent a box rather than reserve one.
	 *
	 * @param string $tag  The tag.
	 * @param string $name Attribute name.
	 */
	private static function attr_int( string $tag, string $name ): int {
		// The value must be ENTIRELY digits. Matching a leading run would read
		// `width="50%"` as 50 and scale from a percentage as though it were
		// pixels — inventing a box rather than declining to guess.
		// Lookbehind for the same reason as set_attr(): `\bwidth=` also reads
		// `data-width=`, so a slider's own metadata was scaled from as though
		// it were a rendered dimension.
		if ( ! preg_match( '#(?<![-\w])' . preg_quote( $name, '#' ) . '\s*=\s*(?:"(\d+)"|\'(\d+)\'|(\d+)(?=[\s/>]))#i', $tag, $m ) ) {
			return 0;
		}
		$value = '' !== ( $m[1] ?? '' ) ? $m[1] : ( '' !== ( $m[2] ?? '' ) ? $m[2] : ( $m[3] ?? '' ) );
		return (int) $value;
	}

	/**
	 * WordPress names resized files `<name>-WxH.<ext>` — when the suffix is
	 * present it IS the rendered size, resolvable with zero I/O (works for
	 * CDN-hosted copies too). Pure — unit-tested.
	 *
	 * @return int[]|null [width, height] or null.
	 */
	public static function parse_size_suffix( string $src ): ?array {
		$path = (string) preg_replace( '/[?#].*$/', '', $src );
		if ( preg_match( '#-(\d{1,4})x(\d{1,4})\.(?:jpe?g|png|gif|webp|avif)$#i', $path, $m ) ) {
			$w = (int) $m[1];
			$h = (int) $m[2];
			if ( $w > 0 && $h > 0 ) {
				return array( $w, $h );
			}
		}
		return null;
	}

	/**
	 * Intrinsic size of an image hosted on another domain.
	 *
	 * An image the site does not host is still an image whose dimensions
	 * decide whether the page jumps while it loads. Refusing to look them up
	 * was leaving real layout shift unfixed on any site that embeds media from
	 * a CDN, a sister site, or a shared asset host — and telling the owner to
	 * go and edit their content, which is not a fix a caching plugin should be
	 * proud of.
	 *
	 * The reason for the old refusal was sound but too broad: a page render
	 * must never block on somebody else's server. So this fetches only the
	 * first few KB — enough for the header of every format WordPress
	 * supports — with a short timeout, and caches the answer (successes AND
	 * failures) so a URL is fetched once rather than once per pageview.
	 *
	 * By default it runs only when something has already warmed the cache
	 * off-request (the preloader, a cron pass, WP-CLI). A visitor's request
	 * therefore never waits on it. A site that would rather pay the cost
	 * inline can opt in:
	 *
	 *     add_filter( 'xspeed_lazy_remote_dimensions_inline', '__return_true' );
	 *
	 * and one that wants nothing fetched from other hosts at all can opt out:
	 *
	 *     add_filter( 'xspeed_lazy_remote_dimensions', '__return_false' );
	 *
	 * @param string $src Absolute URL on another host.
	 * @return int[]|null [width, height] or null when it cannot be resolved.
	 */
	private static function remote_dimensions( string $src ): ?array {
		/**
		 * Whether to resolve dimensions for images on other hosts at all.
		 *
		 * @param bool   $enabled Default true.
		 * @param string $src     The image URL.
		 */
		if ( ! apply_filters( 'xspeed_lazy_remote_dimensions', true, $src ) ) {
			return null;
		}

		if ( ! function_exists( 'wp_remote_get' ) ) {
			return null;
		}

		// Only http(s). A data: or blob: src has no server to ask.
		if ( ! preg_match( '#^https?://#i', $src ) ) {
			return null;
		}

		/**
		 * Whether a front-end request may perform the fetch itself.
		 *
		 * Off by default: the whole point of the cache is that a visitor
		 * never waits on another host. Warm passes (cron, preloader, CLI)
		 * set this true for themselves.
		 *
		 * @param bool $inline Default false.
		 */
		$inline = (bool) apply_filters( 'xspeed_lazy_remote_dimensions_inline', self::$warming );
		if ( ! $inline ) {
			return null;
		}

		// 32KB covers the header of JPEG, PNG, GIF, WebP and AVIF. Range is a
		// request, not a guarantee — a server that ignores it sends the whole
		// file, which the timeout still bounds.
		$resp = wp_remote_get(
			$src,
			array(
				'timeout'    => 5,
				'headers'    => array( 'Range' => 'bytes=0-32767' ),
				'user-agent' => 'xSpeed/dimension-probe',
			)
		);
		if ( is_wp_error( $resp ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( 200 !== $code && 206 !== $code ) {
			return null;
		}

		$body = (string) wp_remote_retrieve_body( $resp );
		if ( '' === $body ) {
			return null;
		}

		// getimagesizefromstring reads the header out of the bytes we already
		// have — no second request, no temp file.
		$size = @getimagesizefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a truncated or non-image body must degrade to null, not warn.
		if ( is_array( $size ) && ! empty( $size[0] ) && ! empty( $size[1] ) ) {
			return array( (int) $size[0], (int) $size[1] );
		}
		return null;
	}

	/**
	 * Resolve dimensions from an image URL, cheapest first:
	 *   1. `-WxH` filename suffix (no I/O).
	 *   2. Intrinsic size of the local file when src is under uploads
	 *      (getimagesize on the header — no remote fetches, ever).
	 *   3. Attachment lookup by URL (uploads-hosted src only).
	 * Results — including failures — are cached per URL in a bounded
	 * transient so each image pays the lookup once, not per pageview.
	 *
	 * @return int[]|null [width, height] or null.
	 */
	private static function dimensions_for_src( string $src ): ?array {
		$suffix = self::parse_size_suffix( $src );
		if ( $suffix ) {
			return $suffix;
		}

		if ( ! function_exists( 'wp_get_upload_dir' ) || ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$uploads = wp_get_upload_dir();
		$baseurl = isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';
		$basedir = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';

		// The cache is consulted BEFORE the local/remote split, so a remote
		// image pays its lookup once for the life of the transient rather
		// than once per page render.
		if ( null === self::$src_dims_cache ) {
			$stored               = get_transient( 'xspeed_img_dims' );
			self::$src_dims_cache = is_array( $stored ) ? $stored : array();
		}
		$key = md5( $src );
		if ( array_key_exists( $key, self::$src_dims_cache ) ) {
			$hit = self::$src_dims_cache[ $key ];
			if ( is_array( $hit ) ) {
				return $hit;
			}
			// A cached FAILURE, not a cached answer. A front-end render
			// honours it — that is the whole point, one failed lookup must
			// not cost a request on every pageview. A warm pass does NOT:
			// it was asked to resolve these, nothing is waiting on it, and
			// the usual reason for a failure is a moment of bad luck rather
			// than an image that can never be measured.
			//
			// Without this, one slow response poisoned a URL for the life of
			// the transient. It happened on a real site: 15 images cached as
			// failures, and every later warm returned "resolved: 0" while the
			// page kept shifting.
			if ( ! self::$warming || ! self::failure_is_retryable( $hit ) ) {
				return null;
			}
		}

		$is_local = '' !== $baseurl && '' !== $basedir && 0 === strpos( $src, $baseurl );

		$dims = null;

		if ( $is_local ) {
			$relative = (string) preg_replace( '/[?#].*$/', '', substr( $src, strlen( $baseurl ) ) );
			if ( false === strpos( $relative, '..' ) ) {
				$file = $basedir . $relative;
				if ( is_file( $file ) ) {
					$size = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- non-image/corrupt file must degrade to null, not warn.
					if ( is_array( $size ) && ! empty( $size[0] ) && ! empty( $size[1] ) ) {
						$dims = array( (int) $size[0], (int) $size[1] );
					}
				}
			}

			// File not on disk (offloaded originals) — one DB lookup by URL.
			if ( null === $dims && function_exists( 'attachment_url_to_postid' ) ) {
				$id = (int) attachment_url_to_postid( $src );
				if ( $id > 0 ) {
					$dims = self::dimensions_for_attachment( $id );
				}
			}
		} else {
			$dims = self::remote_dimensions( $src );
		}

		// Cache success AND failure (0), bounded so the blob can't grow
		// unbounded on media-heavy sites.
		if ( count( self::$src_dims_cache ) >= 500 ) {
			self::$src_dims_cache = array_slice( self::$src_dims_cache, 250, null, true );
		}
		// A resolved size is permanent — the file's intrinsic dimensions do
		// not change under the same URL. A failure is a snapshot of one
		// moment, so it is stored as a TIMESTAMP rather than a bare 0 and
		// stops counting after a while. Storing both the same way is what let
		// a transient blip look identical to "this can never be measured".
		self::$src_dims_cache[ $key ] = null === $dims ? time() : $dims;
		if ( function_exists( 'set_transient' ) ) {
			set_transient( 'xspeed_img_dims', self::$src_dims_cache, DAY_IN_SECONDS );
		}
		return $dims;
	}

	/**
	 * @return int[]|null [width, height] or null
	 */
	private static function dimensions_for_attachment( int $attachment_id ): ?array {
		if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
			return null;
		}
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $meta ) || empty( $meta['width'] ) || empty( $meta['height'] ) ) {
			return null;
		}
		return array( (int) $meta['width'], (int) $meta['height'] );
	}

	private static function is_excluded( string $tag, array $opts ): bool {
		$excluded = $opts['excluded_images'] ?? array();
		if ( ! is_array( $excluded ) || empty( $excluded ) ) {
			return false;
		}
		foreach ( $excluded as $pattern ) {
			$pattern = (string) $pattern;
			if ( '' === $pattern ) {
				continue;
			}
			if ( false !== stripos( $tag, $pattern ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace <script>, <style>, <noscript>, <pre>, <code> blocks with
	 * placeholder tokens before tag rewriting. Returns [stubbed_html,
	 * stubs_map]. Restore via restore_safe_blocks().
	 *
	 * @return array{0: string, 1: array<string,string>}
	 */
	private static function stub_safe_blocks( string $html ): array {
		$stubs = array();
		$re    = '#<(script|style|noscript|pre|code)\b[^>]*>.*?</\1>#is';
		$out   = preg_replace_callback(
			$re,
			static function ( $m ) use ( &$stubs ) {
				$key            = '<!--XSPEED_LAZY_STUB_' . count( $stubs ) . '-->';
				$stubs[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		return array( (string) $out, $stubs );
	}

	private static function restore_safe_blocks( string $html, array $stubs ): string {
		if ( empty( $stubs ) ) {
			return $html;
		}
		return strtr( $html, $stubs );
	}

	private static function opts(): array {
		if ( null === self::$opts ) {
			self::$opts = Settings_Manager::get( 'lazy' );
		}
		return self::$opts;
	}

	/**
	 * How long a failed lookup is trusted before a warm pass tries again.
	 *
	 * Long enough that a genuinely unmeasurable URL is not re-fetched on every
	 * crawl, short enough that an outage does not cost a day of layout shift.
	 */
	private const FAILURE_RETRY_AFTER = 900; // 15 minutes.

	/**
	 * Whether a stored failure is old enough to be worth retrying.
	 *
	 * Legacy entries were written as a bare `0` with no timestamp. Those are
	 * always retryable: they predate this distinction, and one extra request
	 * for each is a far better outcome than leaving a site permanently unable
	 * to resolve images it could resolve today.
	 *
	 * @param mixed $entry Stored cache value.
	 */
	private static function failure_is_retryable( $entry ): bool {
		if ( ! is_int( $entry ) || $entry <= 0 ) {
			return true; // legacy `0`, or nonsense — retry.
		}
		return ( time() - $entry ) >= self::FAILURE_RETRY_AFTER;
	}

	/**
	 * Whether this URL's dimensions are already known (or known-unresolvable).
	 *
	 * Lets a caller skip URLs that would cost nothing to look up, so a bounded
	 * batch spends its budget on images it has not seen. Without this a capped
	 * collector re-picks the same first N images every pass — they are always
	 * in the same DOM order — and anything past the cap is never resolved at
	 * all, however many times the crawl runs.
	 *
	 * Reads the cache only; never fetches.
	 *
	 * @param string $src Absolute image URL.
	 */
	public static function dimensions_known( string $src ): bool {
		if ( ! function_exists( 'get_transient' ) ) {
			return false;
		}
		if ( null === self::$src_dims_cache ) {
			$stored               = get_transient( 'xspeed_img_dims' );
			self::$src_dims_cache = is_array( $stored ) ? $stored : array();
		}
		$key = md5( $src );
		if ( ! array_key_exists( $key, self::$src_dims_cache ) ) {
			return false;
		}
		$hit = self::$src_dims_cache[ $key ];
		if ( is_array( $hit ) ) {
			return true;
		}
		// A failure that has aged out is NOT known — reporting it as known
		// would make the crawl skip the one URL that has become worth
		// retrying.
		return ! self::failure_is_retryable( $hit );
	}

	/**
	 * Resolve and cache dimensions for a batch of image URLs.
	 *
	 * Meant for anything running OFF a visitor's request — the preloader
	 * crawling the sitemap, a cron pass, `wp xspeed lazy warm-dimensions`.
	 * Once warmed, the front end serves the dimensions from cache, so the
	 * layout shift is fixed without a single visitor waiting on another host.
	 *
	 * @param string[] $urls Absolute image URLs.
	 * @return int How many were resolved.
	 */
	public static function warm_dimensions( array $urls ): int {
		$resolved       = 0;
		self::$warming  = true;
		try {
			foreach ( array_unique( $urls ) as $url ) {
				if ( ! is_string( $url ) || '' === $url ) {
					continue;
				}
				if ( self::dimensions_for_src( $url ) ) {
					$resolved++;
				}
			}
		} finally {
			// In a finally so a throw mid-batch cannot leave the flag set and
			// silently turn every later front-end render into a fetcher.
			self::$warming = false;
		}
		return $resolved;
	}

	/**
	 * Test-only: clear cached opts + counter between assertions.
	 */
	public static function reset_state(): void {
		self::$opts           = null;
		self::$image_counter  = 0;
		self::$budget_eager   = array();
		self::$priority_claimed = false;
		self::$hidden_ranges    = array();
		self::$in_hidden        = false;
		self::$priority_reserved = false;
		self::$background_counter = 0;
		self::$src_dims_cache = null;
		self::$facade_used    = false;
		self::$warming        = false;
		// Both gate whether the autoplay restorer is printed. Left set, one
		// page carrying a video would make every later response in the same
		// process ship the script — and, worse for the preloader, a warmed
		// page could inherit a decision made for a different URL.
		self::$deferred_autoplay         = false;
		self::$has_deferred_video_markup = false;
	}
}
