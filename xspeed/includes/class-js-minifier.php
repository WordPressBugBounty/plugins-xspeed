<?php
/**
 * Js_Minifier: the bundled JS minifier, unable to read a file that an
 * inline script body happens to name (#1138). See Minify_Read_Guard.
 *
 * Callers check class_exists( '\MatthiasMullie\Minify\JS' ) first, because
 * the parent comes from vendor/.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Js_Minifier extends \MatthiasMullie\Minify\JS {
	use Minify_Read_Guard;
}
