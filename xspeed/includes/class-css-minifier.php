<?php
/**
 * Css_Minifier: the bundled CSS minifier, unable to read any file the CSS
 * names (#1138). See Minify_Read_Guard for why.
 *
 * `@import` always stays a reference, rebased as before. A stylesheet's
 * small image and font `url()`s are still embedded when they sit inside
 * wp-content or wp-includes; text never embeds anything.
 *
 * Callers check class_exists( '\MatthiasMullie\Minify\CSS' ) first, because
 * the parent comes from vendor/.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Css_Minifier extends \MatthiasMullie\Minify\CSS {
	use Minify_Read_Guard;
}
