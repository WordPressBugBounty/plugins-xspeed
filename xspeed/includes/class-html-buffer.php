<?php
/**
 * Html_Buffer: the one gate every xSpeed HTML output buffer passes.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a buffer that rewrites the page's HTML may open, and keeps
 * its callback off a response that turns out not to be HTML.
 *
 * The page cache steps aside for a POST, and that is when the other buffers
 * opened their own: Turbo Render, Defer inline JS, Combine CSS, the Delay JS
 * and Minify JS passes, Third-party assets, Resource hints, Local analytics
 * and Footer images. None checked the request method or whether the
 * request was JSON. FacetWP refreshes its results by POSTing JSON to the
 * page URL, and every filter click on a client's store came back as an
 * empty 500 (#1015).
 *
 * Each buffer keeps its own conditions; this is the check they share. An
 * add-on that opens its own page buffer asks it too.
 */
final class Html_Buffer {

	/**
	 * May an xSpeed buffer that rewrites HTML open on this request?
	 *
	 * Only for GET and HEAD, and never for a request that asks for or sends
	 * JSON. A form post or an API call is not a page.
	 */
	public static function may_open(): bool {
		$open = self::request_is_page();

		/**
		 * Filter: xspeed_open_html_buffers
		 *
		 * Whether xSpeed opens any of its own HTML output buffers on this
		 * request. Return false to keep every one of them out, for an
		 * endpoint that answers on a page URL with something other than a
		 * page. The page cache's own buffer has its own rules and is not
		 * affected.
		 *
		 * @param bool $open True for a GET or HEAD request that is not JSON.
		 */
		return (bool) apply_filters( 'xspeed_open_html_buffers', $open );
	}

	/**
	 * Wrap a buffer callback so a response that is not HTML passes through.
	 *
	 * A GET can still be answered with JSON or XML on a page URL. The
	 * response's Content-Type is known by the time the callback runs, so it
	 * is checked there.
	 *
	 * @param callable $callback fn( string $buffer, int $phase ): string.
	 * @return callable
	 */
	public static function guard( callable $callback ): callable {
		return static function ( $buffer, $phase = PHP_OUTPUT_HANDLER_FINAL ) use ( $callback ) {
			if ( ! is_string( $buffer ) || ! self::response_is_html() ) {
				return $buffer;
			}
			return $callback( $buffer, $phase );
		};
	}

	/**
	 * Is the response going out as HTML? No Content-Type header counts as
	 * HTML, which is what PHP sends by default.
	 */
	public static function response_is_html(): bool {
		$type = '';
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				$type = trim( substr( $header, strlen( 'content-type:' ) ) );
			}
		}
		return '' === $type || false !== stripos( $type, 'html' );
	}

	/** A GET or HEAD request that neither sends nor asks for JSON. */
	private static function request_is_page(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared to two constants only.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return false;
		}
		if ( Cache::request_wants_json() ) {
			return false;
		}
		return ! ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() );
	}
}
