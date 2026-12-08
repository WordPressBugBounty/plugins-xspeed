<?php
/**
 * Minify_Read_Guard: keeps the bundled minifier from reading any file the
 * text names (#1138).
 *
 * matthiasmullie/minify decides whether to open a file in one place,
 * canImportFile(). add() asks it to tell a path from code, so a raw-text
 * body that happens to be a readable path was read from disk; the CSS
 * minifier also asks it before inlining an `@import` target or base64ing a
 * `url()` image, resolved from the server root when the text has no source
 * file. A `<style>` or `<script>` in a page could therefore put
 * wp-config.php or a .env into the cached HTML. Upstream has no fix;
 * WP-Optimize and Breeze patched their own copies the same way.
 *
 * The gate:
 *  - opens for the source file a caller named through from_file();
 *  - never opens for text from from_text(): with no source file the library
 *    resolves every path from the server root, which no stylesheet means;
 *  - for a file's `url()`, opens only for an image or font extension the
 *    library embeds, at a real path inside wp-content or wp-includes;
 *  - never opens for an `@import`. The library minifies an inlined import
 *    with `new self()`, which names its own unguarded class, not this one,
 *    so that file's imports would be read with no gate at all. The import
 *    stays a reference, rebased as before, and the browser fetches it.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

trait Minify_Read_Guard {

	/** True only while from_file() loads the caller's own source file. */
	private bool $reading_source = false;

	/** Set by from_file(): the text has a real location to resolve against. */
	private bool $has_source = false;

	/**
	 * Minify text. Nothing is read from disk, whatever the text says.
	 *
	 * @param string $code CSS or JavaScript.
	 */
	public static function from_text( string $code ): self {
		$minifier = new self();
		$minifier->add( $code );
		return $minifier;
	}

	/**
	 * Minify one file on disk. The file itself is read; what it names is
	 * read only within the limits canImportFile() sets.
	 *
	 * @param string $path Absolute path the caller has already validated.
	 */
	public static function from_file( string $path ): self {
		$minifier                 = new self();
		$minifier->has_source     = true;
		$minifier->reading_source = true;
		try {
			$minifier->add( $path );
		} finally {
			$minifier->reading_source = false;
		}
		return $minifier;
	}

	/**
	 * The library's only check before it opens a file.
	 *
	 * @param string $path Path the library wants to read.
	 * @return bool
	 */
	protected function canImportFile( $path ) {
		if ( $this->reading_source ) {
			return parent::canImportFile( $path );
		}
		if ( ! $this->has_source || ! property_exists( $this, 'importExtensions' ) ) {
			return false;
		}
		$path = (string) $path;
		$ext  = strtolower( (string) pathinfo( (string) wp_parse_url( $path, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		// Image and font types only: `css` is an @import (see above), and an
		// empty or unknown extension is never an asset the library embeds.
		if ( '' === $ext || ! array_key_exists( $ext, $this->importExtensions ) ) {
			return false;
		}
		if ( ! parent::canImportFile( $path ) ) {
			return false;
		}
		$real = realpath( $path );
		return false !== $real && self::inside_asset_roots( $real );
	}

	/**
	 * Whether a resolved path sits under wp-content or wp-includes.
	 *
	 * @param string $real Path already passed through realpath().
	 */
	private static function inside_asset_roots( string $real ): bool {
		$roots = array();
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( defined( 'ABSPATH' ) ) {
			$roots[] = ABSPATH . ( defined( 'WPINC' ) ? WPINC : 'wp-includes' );
		}
		foreach ( $roots as $root ) {
			$root = realpath( $root );
			if ( false !== $root && 0 === strpos( $real, rtrim( $root, '/\\' ) . DIRECTORY_SEPARATOR ) ) {
				return true;
			}
		}
		return false;
	}
}
