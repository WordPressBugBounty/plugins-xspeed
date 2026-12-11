<?php
/**
 * CDN module — rewrites local asset URLs to a user-supplied pull-zone
 * CDN hostname (BunnyCDN, KeyCDN, Cloudflare R2, custom).
 *
 * Tier: Free per FEATURES.md "CDN Integration" §1-6 (LiteSpeed parity).
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Cdn;

defined( 'ABSPATH' ) || exit;

use XSpeed\Cdn_Rewriter;
use XSpeed\Module;

final class CdnModule extends Module {

	public const SLUG    = 'cdn';
	public const TIER    = self::TIER_FREE;
	public const VERSION = '1.0.0';

	/** See Module::PLAIN_FIELDS. */
	public const PLAIN_FIELDS = array(
		'enabled' => false,
	);

	/**
	 * template_redirect priority of the cache-off buffer. It must open before
	 * Css_Combine_Buffer's, so Combine CSS reads origin URLs first.
	 */
	public const CACHE_OFF_BUFFER_PRIORITY = 9;

	/**
	 * Return the memoized CDN decision for this request.
	 *
	 * The returned options are shared by the resource-hints pass and the CDN
	 * HTML pass. Cache-off requests get a snapshot only after this module has
	 * opened its output buffer.
	 *
	 * @return array|null CDN options for an eligible request, otherwise null.
	 */
	public static function rewrite_context(): ?array {
		if ( ! self::$rewrite_booted ) {
			return null;
		}
		if ( self::$cache_off ) {
			return self::$buffer_opened ? self::$buffer_context : null;
		}
		if ( self::$context_resolved ) {
			return self::$request_context;
		}
		self::$context_resolved = true;
		self::$request_context  = self::resolve_context( true );
		return self::$request_context;
	}

	/** Clear the request snapshot so unit tests can exercise another request. */
	public static function reset_rewrite_context(): void {
		self::$rewrite_booted   = false;
		self::$cache_off        = false;
		self::$context_resolved = false;
		self::$request_context  = null;
		self::$buffer_opened    = false;
		self::$buffer_context   = null;
		self::$buffering        = false;
	}

	public function ui_metadata(): array {
		return array(
			'label'       => __( 'CDN', 'xspeed' ),
			'icon'        => 'Globe',
			'description' => __( 'Serve images, fonts, CSS and JS from a CDN such as BunnyCDN or KeyCDN.', 'xspeed' ),
			'group'       => 'network',
		);
	}

	public function settings_schema(): array {
		return array(
			'enabled' => array(
				'type'        => 'bool',
				'default'     => false,
				'label'       => __( 'Enable CDN', 'xspeed' ),
				'description' => __( 'Load static files from the CDN address below. Set up the CDN to pull files from this site first.', 'xspeed' ),
			),
			'cdn_url' => array(
				'type'        => 'string',
				'default'     => '',
				'label'       => __( 'CDN URL', 'xspeed' ),
				'description' => __( 'The CDN address, for example cdn.example.com. xSpeed removes https:// and any trailing slash.', 'xspeed' ),
				'dependsOn'   => array( 'field' => 'enabled' ),
			),
			'included_extensions' => array(
				'type'        => 'list',
				'default'     => Cdn_Rewriter::DEFAULT_EXTENSIONS,
				'item_type'   => 'string',
				'label'       => __( 'File types to serve', 'xspeed' ),
				'description' => __( 'Only files with these extensions load from the CDN. The defaults cover images, fonts, CSS, JS and common media.', 'xspeed' ),
				'dependsOn'   => array( 'field' => 'enabled' ),
			),
			'excluded_patterns' => array(
				'type'        => 'list',
				'default'     => array(),
				'item_type'   => 'string',
				'label'       => __( 'Excluded paths', 'xspeed' ),
				'description' => __( 'Files whose path matches a pattern load from your server, not the CDN. Use * as a wildcard, for example /private/* or *.pdf.', 'xspeed' ),
				'dependsOn'   => array( 'field' => 'enabled' ),
			),
		);
	}

	public function conflicts(): array {
		return array(
			array(
				'plugin'   => 'cdn-enabler/cdn-enabler.php',
				'feature'  => 'cdn.rewrite',
				'strategy' => \XSpeed\Conflict_Registry::STRATEGY_REFUSE,
				'reason'   => 'CDN Enabler rewrites the same URLs; running both will double-rewrite or produce broken hosts.',
			),
		);
	}

	public function boot(): void {
		/*
		 * Deferred to `init`. This module reads its own settings to decide
		 * what to hook, and reading settings builds settings_schema(), whose
		 * labels are declared through __(). boot() runs on `plugins_loaded`,
		 * before `after_setup_theme` — the point WordPress 6.7+ treats as the
		 * earliest safe moment to translate — so doing that here fires
		 * _load_textdomain_just_in_time on every request AND resolves the
		 * labels against a domain that is not loaded yet.
		 *
		 * Everything below hooks actions that fire after `init`, so running
		 * one hook later is equivalent.
		 */
		add_action( 'init', array( $this, 'boot_on_init' ) );
	}

	/**
	 * The real boot body — see boot() for why it runs on `init`.
	 */
	public function boot_on_init(): void {
		// Always-on: normalize cdn_url on save (admin context too).
		add_filter( 'pre_update_option_xspeed_module_cdn', array( $this, 'normalize_on_save' ), 10, 1 );

		// CDN URLs are baked into cached HTML, so a settings change that
		// isn't followed by a purge is invisible: the user edits the CDN
		// host, reloads, sees the old host still served from cache, and
		// concludes the feature is broken. Also keeps the font-CORS rules
		// in .htaccess in step with the enabled flag.
		add_action( 'update_option_xspeed_module_cdn', array( $this, 'on_settings_change' ), 10, 0 );

		if ( is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		if ( $this->plain_fields_empty( array( 'enabled' ) ) ) {
			return;
		}
		// Rewriting asset hosts under a builder editor sends the editor's own
		// scripts to the CDN, where the copy can be stale or absent. (#281)
		// Asked after the settings: it asks the page builders themselves
		// (Elementor loads the page's document), wasted while this is off. (#1159)
		if ( \XSpeed\Builder_Editor::is_active() ) {
			return;
		}
		$opts = $this->get_settings();
		if ( empty( $opts['enabled'] ) || empty( $opts['cdn_url'] ) ) {
			return;
		}
		// Something else on the site has taken over serving these files. The
		// switch stays as the owner left it, and nothing is rewritten while
		// the block lasts. See Module::blocked_by().
		if ( null !== $this->blocked_by() ) {
			return;
		}
		self::$rewrite_booted = true;
		self::$cache_off      = ! $this->cache_enabled();
		Cdn_Rewriter::reset_state();

		// Attachment URLs still go through their own filter: media-library
		// URLs are frequently consumed as PHP strings (feeds, oEmbed, REST
		// echoes) rather than emitted into the page HTML we rewrite below.
		add_filter( 'wp_get_attachment_url', array( $this, 'rewrite_attachment_url' ), 1000 );

		// Preconnect to the CDN host. Every asset on the page now resolves
		// there, so paying the DNS + TLS handshake once up front rather than
		// on first asset request is worth the one tag.
		add_filter( 'wp_resource_hints', array( $this, 'add_preconnect' ), 10, 2 );

		// Whole-page pass.
		//
		// This module used to hook only the_content, post_thumbnail_html and
		// widget_text_content — four filters that between them can never
		// contain a stylesheet, a script or a font. So `css`, `js` and the
		// five font extensions shipped ticked by default and rewrote nothing:
		// a user enabled the CDN, saw them enabled, and found zero requests
		// in their pull zone.
		//
		// Enqueued assets can't be reached with those filters at all, and
		// hooking style_loader_src/script_loader_src would still miss inline
		// url(), hardcoded theme-template images and third-party echo output.
		// One pass over the finished page catches every category at once.
		//
		// It also fixes the srcset split: core builds srcset from
		// wp_get_upload_dir() and never calls wp_get_attachment_url(), so a
		// theme image previously got a CDN `src` and an origin `srcset` in
		// the same tag.
		//
		// Cost: on the cache-write path this runs once per MISS and the CDN
		// URLs bake into the stored HTML, so cache HITs pay nothing. This is
		// what Powered Cache, Breeze and SpeedyCache all do. The trade-off is
		// that turning the CDN off needs a cache purge — handled by
		// purge_on_change() below.
		add_filter(
			'xspeed_cache_final_html',
			static function ( $html ) {
				$context = self::rewrite_context();
				if ( null === $context ) {
					return $html;
				}
				return Cdn_Rewriter::process_html( (string) $html, $context );
			},
			// After Resource Hints (10) so any preload/preconnect tag it
			// injects gets its URL rewritten too.
			20,
			1
		);

		// Cache-off path: the filter above never fires, so buffer the page
		// ourselves. Guarded so we never double-buffer when the cache engine
		// is running.
		if ( self::$cache_off ) {
			add_action(
				'template_redirect',
				static function () {
					if ( self::$buffering || ! self::should_rewrite_request() ) {
						return;
					}
					$context = self::resolve_context( false );
					if ( null === $context ) {
						return;
					}
					// The guard leaves a GET answered as plain text, XML or
					// JSON on a page URL as it was sent. (#1015)
					$opened = ob_start(
						\XSpeed\Html_Buffer::guard(
							static function ( $buffer ) use ( $context ) {
								if ( strlen( (string) $buffer ) < 255 ) {
									return $buffer;
								}
								return Cdn_Rewriter::process_html( (string) $buffer, $context );
							}
						)
					);
					if ( $opened ) {
						self::$buffer_opened  = true;
						self::$buffer_context = $context;
						self::$buffering      = true;
					}
				},
				self::CACHE_OFF_BUFFER_PRIORITY
			);
		}
	}

	/**
	 * Guard against opening our buffer twice on one request.
	 *
	 * @var bool
	 */
	private static $buffering = false;
	/** @var bool Whether boot_on_init passed module-level gates. */
	private static $rewrite_booted = false;
	/** @var bool Whether this request uses the cache-off output buffer. */
	private static $cache_off = false;
	/** @var bool Whether the cache-write request decision has been resolved. */
	private static $context_resolved = false;
	/** @var array|null */
	private static $request_context = null;
	/** @var bool Whether the cache-off buffer really opened. */
	private static $buffer_opened = false;
	/** @var array|null */
	private static $buffer_context = null;

	/** Resolve the request gate and settings once for the active HTML path. */
	private static function resolve_context( bool $check_request ): ?array {
		if ( $check_request && ! self::should_rewrite_request() ) {
			return null;
		}
		$opts = \XSpeed\Settings_Manager::get( self::SLUG );
		if ( empty( $opts['enabled'] ) || empty( $opts['cdn_url'] ) || Cdn_Rewriter::is_dev_host() ) {
			return null;
		}
		return $opts;
	}

	/**
	 * Should this request have its asset URLs rewritten at all?
	 *
	 * The module's original bail set covered admin / AJAX / cron / REST only.
	 * These four are the remaining request types where a CDN URL is either
	 * wrong or actively unhelpful:
	 *
	 *   - Previews render unsaved content for one logged-in author; pointing
	 *     their assets at a pull zone caches a draft at the edge.
	 *   - robots.txt and trackbacks are not HTML and have no assets.
	 *   - Non-GET requests are form posts and API calls, never a page whose
	 *     asset URLs matter.
	 */
	public static function should_rewrite_request(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
			: 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return false;
		}
		// A JSON request, or one a site turned every xSpeed buffer off for. (#1015)
		if ( ! \XSpeed\Html_Buffer::may_open() ) {
			return false;
		}
		if ( function_exists( 'is_preview' ) && is_preview() ) {
			return false;
		}
		if ( function_exists( 'is_robots' ) && is_robots() ) {
			return false;
		}
		if ( function_exists( 'is_trackback' ) && is_trackback() ) {
			return false;
		}
		if ( function_exists( 'is_feed' ) && is_feed() ) {
			return false;
		}

		/**
		 * Final say on whether to rewrite asset URLs for this request.
		 *
		 * @param bool $should Whether to rewrite.
		 */
		return (bool) apply_filters( 'xspeed_cdn_should_rewrite', true );
	}

	/**
	 * Is the page cache on? When it is, Cache::finalize_buffer() runs and our
	 * xspeed_cache_final_html filter fires — so we must NOT also ob_start().
	 */
	private function cache_enabled(): bool {
		$legacy = \XSpeed\Settings_Manager::get( 'legacy' );
		if ( is_array( $legacy ) && ! empty( $legacy['cache_enabled'] ) ) {
			return true;
		}
		$opts = get_option( 'xspeed_options' );
		return is_array( $opts ) && ! empty( $opts['cache_enabled'] );
	}

	/**
	 * Settings changed — purge the page cache and re-sync the font-CORS
	 * rules in .htaccess.
	 */
	public function on_settings_change(): void {
		$this->sync_font_cors();
		if ( class_exists( '\\XSpeed\\Cache' ) ) {
			\XSpeed\Cache::purge_all( 'cdn settings change' );
			// purge_all() only reaches what we wrote. The attachment-URL
			// filter below runs DURING render, so a page builder that caches
			// rendered output has already stored the old host — Elementor
			// keeps it in `_elementor_element_cache` for 24 h and in
			// `uploads/elementor/css/post-<id>.css` with no expiry at all.
			// Without this, turning the CDN OFF keeps serving the dead host
			// (images 404 once the pull zone lapses) and turning it ON leaves
			// the LCP hero on the origin — both for a day or more, both after
			// a purge the user watched succeed.
			\XSpeed\Cache::purge_render_caches( 'cdn settings change' );
		}
	}

	/**
	 * Write (or remove) the Apache/LiteSpeed font-CORS block.
	 *
	 * nginx hosts get the same directives through nginx_directives() and the
	 * unified server-block snippet instead — we can't write their config.
	 */
	public function sync_font_cors(): void {
		if ( ! class_exists( '\\XSpeed\\Server' ) || ! \XSpeed\Server::supports_htaccess() ) {
			return;
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			return;
		}

		$opts   = $this->get_settings();
		$active = ! empty( $opts['enabled'] ) && ! empty( $opts['cdn_url'] );

		$rules = $active
			? array(
				'<IfModule mod_headers.c>',
				'  # Allow the CDN to pull webfonts cross-origin.',
				'  <FilesMatch "\\.(woff2?|ttf|otf|eot)$">',
				'    Header always set Access-Control-Allow-Origin "*"',
				'  </FilesMatch>',
				'</IfModule>',
			)
			: array();

		// ABSPATH rather than get_home_path(): that function lives in
		// wp-admin/includes/file.php, which is not loaded on a REST, CLI or
		// cron request — and because this class is namespaced, the
		// unqualified call resolved to XSpeed\Modules\Cdn\get_home_path()
		// and fatalled on every real save, including disabling the module.
		// This mirrors class-gzip.php, and the file_exists() guard it brings
		// also stops insert_with_markers() creating a stray .htaccess at the
		// WP root on a subdirectory install.
		$htaccess = ABSPATH . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			// Nothing to amend, and nothing to clean up.
			if ( empty( $rules ) ) {
				return;
			}
			if ( ! is_writable( ABSPATH ) ) {
				return;
			}
		}

		insert_with_markers( $htaccess, 'xSpeed CDN', $rules );
	}

	/**
	 * Font CORS for the origin.
	 *
	 * We ship the five font extensions enabled by default, and now that CSS
	 * actually reaches the CDN, `@font-face` inside those stylesheets
	 * resolves against the CDN host too. A font fetched cross-origin is a
	 * CORS request: without `Access-Control-Allow-Origin` on the ORIGIN
	 * response, the CDN caches a response the browser then refuses, and every
	 * webfont silently falls back to a system face.
	 *
	 * This was latent before — nothing reached the CDN, so nothing broke.
	 * Fixing the rewrite without this would turn a dead setting into a live
	 * regression, which is why it ships in the same change.
	 *
	 * @return string|null nginx directives, or null when the CDN is off.
	 */
	public function nginx_directives(): ?string {
		$opts = $this->get_settings();
		if ( empty( $opts['enabled'] ) || empty( $opts['cdn_url'] ) ) {
			return null;
		}
		return "# Allow the CDN to pull webfonts cross-origin.\n"
			. "location ~* \\.(woff2?|ttf|otf|eot)$ {\n"
			. "    add_header Access-Control-Allow-Origin \"*\" always;\n"
			. "}";
	}

	/**
	 * Emit a preconnect hint for the CDN host.
	 *
	 * @param array  $hints         URLs for this relation type.
	 * @param string $relation_type One of dns-prefetch / preconnect / …
	 * @return array
	 */
	public function add_preconnect( $hints, $relation_type ) {
		if ( 'preconnect' !== $relation_type || ! is_array( $hints ) ) {
			return $hints;
		}
		if ( Cdn_Rewriter::is_dev_host() ) {
			return $hints;
		}
		$opts = $this->get_settings();
		$host = Cdn_Rewriter::normalize_host( (string) ( $opts['cdn_url'] ?? '' ) );
		if ( '' === $host ) {
			return $hints;
		}
		// crossorigin so the hint also warms the connection fonts will use —
		// font requests are CORS requests and would otherwise open a second
		// connection.
		$hints[] = array(
			'href'        => '//' . $host,
			'crossorigin' => 'anonymous',
		);
		return $hints;
	}

	public function rewrite_attachment_url( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}
		return Cdn_Rewriter::rewrite_url( $url, $this->get_settings() );
	}

	/**
	 * pre_update_option filter — strips https:// + trailing slash from
	 * cdn_url before storage, so we always work against a bare host.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public function normalize_on_save( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( isset( $value['cdn_url'] ) ) {
			$value['cdn_url'] = Cdn_Rewriter::normalize_host( (string) $value['cdn_url'] );
		}
		return $value;
	}

	public function cli_commands(): array {
		return array(
			array(
				'name'      => 'xspeed cdn',
				'risk'      => array( '' => 'read', 'status' => 'read', 'test' => 'read' ),
				'callback'  => array( $this, 'cli_handler' ),
				'shortdesc' => 'Show CDN settings + test rewriting a URL.',
				'ai_hint'   => 'Is a CDN configured, and does URL rewriting work? Use to check whether assets are served from the CDN, or to test what a given URL rewrites to before trusting the setting.',
				'synopsis'  => array(
					array(
						'type'     => 'positional',
						'name'     => 'action',
						'options'  => array( 'status', 'test' ),
						'optional' => true,
					),
					array(
						'type'     => 'assoc',
						'name'     => 'url',
						'optional' => true,
					),
				),
			),
		);
	}

	public function cli_handler( array $args, array $assoc ): void {
		$action = $args[0] ?? 'status';
		$opts   = $this->get_settings();
		if ( 'test' === $action ) {
			$url = isset( $assoc['url'] ) ? (string) $assoc['url'] : '';
			if ( '' === $url ) {
				\WP_CLI::error( 'Pass --url=<url> to test rewriting.' );
			}
			Cdn_Rewriter::reset_state();
			\WP_CLI::log( 'in:  ' . $url );
			\WP_CLI::log( 'out: ' . Cdn_Rewriter::rewrite_url( $url, $opts ) );
			return;
		}
		\WP_CLI::log( sprintf( '%-22s %s', 'enabled', ! empty( $opts['enabled'] ) ? 'on' : 'off' ) );
		\WP_CLI::log( sprintf( '%-22s %s', 'cdn_url', (string) ( $opts['cdn_url'] ?? '' ) ) );
		\WP_CLI::log( sprintf( '%-22s %s', 'included_extensions', implode( ',', (array) ( $opts['included_extensions'] ?? array() ) ) ) );
		\WP_CLI::log( sprintf( '%-22s %s', 'excluded_patterns', implode( ',', (array) ( $opts['excluded_patterns'] ?? array() ) ) ) );
	}
}
