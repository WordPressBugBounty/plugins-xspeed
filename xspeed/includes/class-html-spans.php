<?php
/**
 * Offset-preserving HTML spans shared by section stamping and image ranking.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Html_Spans {
	/*
	 * The same spans as `<script\b[^>]*>.*?</script>|…|<!--.*?-->` with /is:
	 * each body runs to the first closing tag. A lazy `.*?` steps through a
	 * body one byte at a time, which made masking a 240 KB shop page cost
	 * 1.3 ms; consuming runs that cannot start the closing tag finds the same
	 * end seven times faster. (#1028)
	 */
	private const MASKED_SPANS = '<script\b[^>]*+>(?:[^<]++|<(?!/script>))*+</script>'
		. '|<textarea\b[^>]*+>(?:[^<]++|<(?!/textarea>))*+</textarea>'
		. '|<noscript\b[^>]*+>(?:[^<]++|<(?!/noscript>))*+</noscript>'
		. '|<!--(?:[^-]++|-(?!->))*+-->';

	/** The tag walk's token: an open or close tag, quoted values stepped over. */
	private const TAG = '#<(/?)([a-zA-Z][a-zA-Z0-9-]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>#';

	/**
	 * Every pass over one page masks it and walks its tags again: Turbo
	 * Render's capture and stamping passes, then the image ranking. The last
	 * page is kept so a repeat costs one string comparison.
	 *
	 * @var array{0:string,1:string}|null
	 */
	private static $last_mask = null;

	/**
	 * Every tag of the last masked page walked, as the TAG pattern finds
	 * them from the start: starts, ends, closing flags, lowercase names.
	 * False when the pattern failed on that page.
	 *
	 * The third entry caches opens_are_tags()' check of the close tags.
	 *
	 * @var array{0:string,1:array{0:int[],1:int[],2:bool[],3:string[]}|false,2:bool|null}|null
	 */
	private static $last_tags = null;

	/** Keep byte offsets stable while hiding raw text and comments from tag walks. */
	public static function mask( string $html ): string {
		if ( null !== self::$last_mask && self::$last_mask[0] === $html ) {
			return self::$last_mask[1];
		}
		$masked          = (string) preg_replace_callback(
			'#' . self::MASKED_SPANS . '#i',
			static fn( array $m ): string => str_repeat( "\0", strlen( $m[0] ) ),
			$html
		);
		self::$last_mask = array( $html, $masked );
		return $masked;
	}

	/** Return the byte after a matching close, or null when containment is uncertain. */
	public static function element_end( string $masked, int $offset ): ?int {
		static $void     = array( 'area' => true, 'base' => true, 'br' => true, 'col' => true, 'embed' => true, 'hr' => true, 'img' => true, 'input' => true, 'link' => true, 'meta' => true, 'param' => true, 'source' => true, 'track' => true, 'wbr' => true );
		static $implicit = array( 'p' => true, 'li' => true, 'dt' => true, 'dd' => true, 'td' => true, 'th' => true, 'tr' => true, 'option' => true, 'optgroup' => true );

		if ( ! preg_match( '#\G<([a-zA-Z][a-zA-Z0-9-]*)#', $masked, $open, 0, $offset ) ) {
			return null;
		}
		$cursor = self::tag_end( $masked, $offset );
		if ( null === $cursor ) {
			return null;
		}
		$stack = array( strtolower( (string) $open[1] ) );
		$tags  = self::tags_from( $masked, $cursor );
		$i     = null === $tags ? 0 : $tags[4];
		$count = null === $tags ? 0 : count( $tags[0] );
		while ( true ) {
			if ( null !== $tags ) {
				if ( $i >= $count ) {
					break;
				}
				$cursor  = $tags[1][ $i ];
				$closing = $tags[2][ $i ];
				$tag     = $tags[3][ $i ];
				++$i;
			} elseif ( preg_match( self::TAG, $masked, $t, PREG_OFFSET_CAPTURE, $cursor ) ) {
				$cursor  = (int) $t[0][1] + strlen( (string) $t[0][0] );
				$closing = '' !== $t[1][0];
				$tag     = strtolower( (string) $t[2][0] );
			} else {
				break;
			}
			if ( isset( $void[ $tag ] ) ) {
				continue;
			}
			if ( ! $closing ) {
				if ( isset( $implicit[ $tag ] ) && end( $stack ) === $tag ) {
					array_pop( $stack );
				}
				$stack[] = $tag;
				continue;
			}
			if ( ! in_array( $tag, $stack, true ) ) {
				if ( isset( $implicit[ $tag ] ) ) {
					continue; // Stray </p>-style close: harmless, skip it.
				}
				return null; // A close for an ancestor: the element never closed.
			}
			while ( ! empty( $stack ) && array_pop( $stack ) !== $tag ) {
				continue;
			}
			if ( empty( $stack ) ) {
				return $cursor;
			}
		}
		return null;
	}

	/**
	 * The tags a walk from $cursor meets, read from the page's own list:
	 * array( starts, ends, closing flags, lowercase names, the index of the
	 * first tag the walk meets ). Null when the walk must search from
	 * $cursor itself, one `preg_match( TAG, …, $cursor )` per tag, as it
	 * always did.
	 *
	 * One preg_match() per tag made the section walks on a large page cost
	 * milliseconds, and a page is walked many times. Its tags are found once
	 * instead. The first tag found from the start at or after $cursor is the
	 * one a search from $cursor finds, unless a tag found from the start
	 * runs across $cursor; each later tag a walk meets then starts where the
	 * one before it ended, so the list and the searches agree to the end.
	 * (#1028)
	 *
	 * @param string $masked From mask().
	 * @param int    $cursor Byte offset the walk starts from.
	 * @return array{0:int[],1:int[],2:bool[],3:string[],4:int}|null
	 */
	public static function tags_from( string $masked, int $cursor ): ?array {
		$tags = self::tags( $masked );
		if ( false === $tags ) {
			return null;
		}
		$starts = $tags[0];
		$lo     = 0;
		$hi     = count( $starts );
		while ( $lo < $hi ) {
			$mid = ( $lo + $hi ) >> 1;
			if ( $starts[ $mid ] < $cursor ) {
				$lo = $mid + 1;
			} else {
				$hi = $mid;
			}
		}
		if ( $lo > 0 && $tags[1][ $lo - 1 ] > $cursor ) {
			return null;
		}
		$tags[] = $lo;
		return $tags;
	}

	/**
	 * Every tag of a masked page, found from its start.
	 *
	 * @return array{0:int[],1:int[],2:bool[],3:string[]}|false
	 */
	private static function tags( string $masked ) {
		if ( null !== self::$last_tags && self::$last_tags[0] === $masked ) {
			return self::$last_tags[1];
		}
		$tags = false;
		if ( false !== preg_match_all( self::TAG, $masked, $m, PREG_OFFSET_CAPTURE ) ) {
			$starts  = array();
			$ends    = array();
			$closing = array();
			$names   = array();
			foreach ( $m[0] as $i => $hit ) {
				$starts[]  = (int) $hit[1];
				$ends[]    = (int) $hit[1] + strlen( (string) $hit[0] );
				$closing[] = '' !== $m[1][ $i ][0];
				$names[]   = strtolower( (string) $m[2][ $i ][0] );
			}
			$tags = array( $starts, $ends, $closing, $names );
		}
		self::$last_tags = array( $masked, $tags, null );
		return $tags;
	}

	/**
	 * Whether each offset starts a tag of the page's list, and a scan for
	 * open tags alone meets the same open tags as the list: no close tag in
	 * it holds another `<` where such a scan could start. Then a tag at one
	 * of these offsets is read whole by any scan of the page, and an
	 * attribute added right after its name changes nothing else a scan
	 * reads. (#1028)
	 *
	 * @param string $masked  From mask().
	 * @param int[]  $offsets Byte offsets of `<`.
	 */
	public static function opens_are_tags( string $masked, array $offsets ): bool {
		$tags = self::tags( $masked );
		if ( false === $tags ) {
			return false;
		}
		if ( null === self::$last_tags[2] ) {
			$plain = true;
			foreach ( $tags[2] as $i => $closing ) {
				$lt = $closing ? strpos( $masked, '<', $tags[0][ $i ] + 1 ) : false;
				if ( false !== $lt && $lt < $tags[1][ $i ] ) {
					$plain = false;
					break;
				}
			}
			self::$last_tags[2] = $plain;
		}
		if ( ! self::$last_tags[2] ) {
			return false;
		}
		$starts = array_flip( $tags[0] );
		foreach ( $offsets as $offset ) {
			if ( ! isset( $starts[ $offset ] ) || $tags[2][ $starts[ $offset ] ] ) {
				return false;
			}
		}
		return true;
	}

	/** Ignore angle brackets inside quoted attributes while finding an opening tag's end. */
	public static function tag_end( string $masked, int $offset ): ?int {
		if ( ! preg_match( '#\G<(/?)[a-zA-Z][a-zA-Z0-9-]*(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>#', $masked, $m, 0, $offset ) ) {
			return null;
		}
		return $offset + strlen( $m[0] );
	}

}
