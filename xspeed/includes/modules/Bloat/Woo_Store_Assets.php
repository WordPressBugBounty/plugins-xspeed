<?php
/**
 * Bloat setting "Load WooCommerce scripts and styles only on store pages".
 *
 * WooCommerce queues its stylesheets and scripts on every front-end page,
 * a blog post included. With the setting on, a page that is not part of the
 * store loses them. Store pages, and pages whose content uses a WooCommerce
 * shortcode or block, keep everything. (#1049)
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Bloat;

defined( 'ABSPATH' ) || exit;

final class Woo_Store_Assets {

	/**
	 * Shortcodes that print store markup and need WooCommerce's styles and
	 * add-to-cart script on whatever page carries them.
	 */
	private const SHORTCODES = array(
		'products',
		'product',
		'product_page',
		'product_category',
		'product_categories',
		'product_attribute',
		'add_to_cart',
		'add_to_cart_url',
		'recent_products',
		'sale_products',
		'best_selling_products',
		'top_rated_products',
		'featured_products',
		'related_products',
		'shop_messages',
		'woocommerce_cart',
		'woocommerce_checkout',
		'woocommerce_my_account',
		'woocommerce_order_tracking',
	);

	/**
	 * Order attribution reads where a shopper came from on the page they land
	 * on. Removing it from a blog post would credit a Google visitor's order
	 * to the blog post's link instead, so it stays unless a site removes it
	 * through `xspeed_woo_asset_handles`.
	 */
	private const KEEP_HANDLES = array( 'sourcebuster-js', 'wc-order-attribution' );

	/** Set when a store block renders before the head is printed. */
	private static bool $block_rendered = false;

	/**
	 * Set when a header block renders: the mini-cart or customer account
	 * that WooCommerce adds to a block theme's header on every page. Those
	 * bring their own block styles and scripts, so the page keeps them and
	 * still loses the shop-wide CSS and jQuery scripts.
	 */
	private static bool $header_block_rendered = false;

	public static function register(): void {
		// A block theme renders its template, header mini-cart included,
		// before wp_head(), so a rendered store block is known in time.
		add_filter( 'render_block', array( __CLASS__, 'note_block' ), 10, 2 );
		// Ahead of Combine JS (priority 999): once a WooCommerce script is in
		// the bundle, dequeuing it only drops its settings
		// (wc_add_to_cart_params and the like) while its code still runs, and
		// the header cart comes up empty.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'dequeue' ), self::EARLY_PRIORITY );
		// Again at the end, for what WooCommerce add-ons queue later. Handles
		// a bundle has absorbed by then are left alone.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'dequeue' ), PHP_INT_MAX );
	}

	/** Before Asset_Combiner::combine_scripts() at 999, after the usual 10-100. */
	public const EARLY_PRIORITY = 900;

	/**
	 * @param mixed $content
	 * @param mixed $block
	 * @return mixed
	 */
	public static function note_block( $content, $block ) {
		$name = is_array( $block ) && is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
		if ( 0 !== strpos( $name, 'woocommerce/' ) ) {
			return $content;
		}
		if ( 'woocommerce/customer-account' === $name || false !== strpos( $name, 'mini-cart' ) ) {
			self::$header_block_rendered = true;
		} else {
			self::$block_rendered = true;
		}
		return $content;
	}

	public static function dequeue(): void {
		if ( is_admin() || wp_doing_ajax() || is_customize_preview() || \XSpeed\Builder_Editor::is_active() ) {
			return;
		}
		if ( self::is_store_page() ) {
			return;
		}

		$styles  = wp_styles();
		$scripts = wp_scripts();
		foreach ( self::handles( $styles->queue, $styles->registered ) as $handle ) {
			wp_dequeue_style( $handle );
		}
		$bundled = class_exists( '\\XSpeed\\Asset_Combiner' ) ? \XSpeed\Asset_Combiner::bundled_handles() : array();
		$dropped = array();
		foreach ( self::handles( $scripts->queue, $scripts->registered ) as $handle ) {
			if ( in_array( $handle, $bundled, true ) ) {
				continue;
			}
			wp_dequeue_script( $handle );
			$dropped[] = $handle;
		}
		// all_deps() (Combine JS calls it to read print groups) has already
		// copied the queue into to_do, and WordPress prints from to_do
		// whatever the queue says now.
		if ( array() !== $dropped && isset( $scripts->to_do ) && is_array( $scripts->to_do ) ) {
			$scripts->to_do = array_values( array_diff( $scripts->to_do, $dropped ) );
		}

		// Product gallery fallback; no gallery on a page outside the store.
		// wc_no_js stays: it swaps the woocommerce-js body class a theme may style.
		remove_action( 'wp_head', 'wc_gallery_noscript' );
	}

	/**
	 * Whether this page is part of the store, so keeps WooCommerce's assets.
	 */
	public static function is_store_page(): bool {
		$keep = self::is_woocommerce_page() || self::$block_rendered || self::content_uses_store( self::queried_content() ) || self::widgets_use_store();

		/**
		 * Filters whether a front-end page keeps WooCommerce's scripts and
		 * styles while "Load WooCommerce scripts and styles only on store
		 * pages" is on.
		 *
		 * Return true for a page that needs them, such as every page of a
		 * classic theme that styles its header cart with WooCommerce's CSS,
		 * or a page builder layout with a product widget.
		 *
		 * @param bool $keep True on shop, product, category, tag, cart,
		 *                   checkout and account pages; on a page whose
		 *                   content (or, on a list such as the blog index,
		 *                   a listed post's content), synced patterns or
		 *                   block template has a WooCommerce shortcode or
		 *                   block other than the header mini-cart and
		 *                   account blocks; and on every page while a
		 *                   sidebar holds a WooCommerce widget or a widget
		 *                   with one of those shortcodes or blocks.
		 */
		return (bool) apply_filters( 'xspeed_woo_asset_pages', $keep );
	}

	/**
	 * Whether post content prints store markup: a WooCommerce shortcode or a
	 * woocommerce/* block.
	 */
	public static function content_uses_store( string $content ): bool {
		if ( '' === $content ) {
			return false;
		}
		if ( false !== strpos( $content, '<!-- wp:woocommerce/' ) ) {
			return true;
		}
		if ( false === strpos( $content, '[' ) ) {
			return false;
		}
		foreach ( self::SHORTCODES as $tag ) {
			if ( has_shortcode( $content, $tag ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The queued handles to drop: anything WooCommerce or its add-ons queue
	 * under a woocommerce / wc- / wc_ name, or from WooCommerce's own folder
	 * (its bundled libraries keep their own names on older versions).
	 *
	 * @param mixed $queue      Queued handles.
	 * @param mixed $registered Registered dependencies, keyed by handle.
	 * @return string[]
	 */
	public static function handles( $queue, $registered ): array {
		if ( ! is_array( $queue ) ) {
			return array();
		}
		$folder = defined( 'WC_PLUGIN_FILE' ) ? '/' . basename( dirname( (string) WC_PLUGIN_FILE ) ) . '/' : '/woocommerce/';
		$drop   = array();
		foreach ( $queue as $handle ) {
			if ( ! is_string( $handle ) || in_array( $handle, self::KEEP_HANDLES, true ) ) {
				continue;
			}
			$src = is_array( $registered ) && isset( $registered[ $handle ] ) && is_object( $registered[ $handle ] )
				? (string) ( $registered[ $handle ]->src ?? '' )
				: '';
			if ( self::$header_block_rendered && self::is_block_asset( $handle, $src ) ) {
				continue;
			}
			if ( 1 === preg_match( '/^(?:woocommerce|wc[-_])/i', $handle ) || ( '' !== $src && false !== strpos( $src, '/plugins' . $folder ) ) ) {
				$drop[] = $handle;
			}
		}

		/**
		 * Filters the WooCommerce handles removed from a page that is not part
		 * of the store. Remove a handle to keep it, or add one to drop it.
		 *
		 * @param string[] $drop Queued style or script handles about to be dequeued.
		 */
		$drop = apply_filters( 'xspeed_woo_asset_handles', $drop );
		return is_array( $drop ) ? array_values( array_filter( $drop, 'is_string' ) ) : array();
	}

	/**
	 * A WooCommerce block's own asset: the wc-blocks-* sheets and scripts, a
	 * block's woocommerce-<block>-style sheet, or a file from its blocks build.
	 */
	private static function is_block_asset( string $handle, string $src ): bool {
		return 1 === preg_match( '/^wc-blocks|^woocommerce-[a-z0-9-]+-style$/i', $handle )
			|| false !== strpos( $src, '/assets/client/blocks/' );
	}

	private static function is_woocommerce_page(): bool {
		foreach ( array( 'is_woocommerce', 'is_cart', 'is_checkout', 'is_account_page' ) as $check ) {
			if ( function_exists( $check ) && $check() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The content this page prints: the post on a single view, every listed
	 * post on a list (blog index, archive, search), since a theme may show
	 * them in full. Synced patterns are resolved, as they render in place.
	 */
	private static function queried_content(): string {
		$posts = array();
		if ( is_singular() ) {
			$posts[] = get_queried_object();
		} elseif ( isset( $GLOBALS['wp_query'] ) && is_object( $GLOBALS['wp_query'] ) && isset( $GLOBALS['wp_query']->posts ) && is_array( $GLOBALS['wp_query']->posts ) ) {
			$posts = $GLOBALS['wp_query']->posts;
		}
		$content = '';
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$content .= self::with_synced_patterns( (string) $post->post_content, 2 ) . "\n";
			}
		}
		return $content;
	}

	/**
	 * Content with each `<!-- wp:block {"ref":N} /-->` followed by that
	 * synced pattern's own content, to $depth levels.
	 */
	private static function with_synced_patterns( string $content, int $depth ): string {
		if ( $depth < 1 || false === strpos( $content, '<!-- wp:block ' ) || ! function_exists( 'get_post' ) ) {
			return $content;
		}
		if ( ! preg_match_all( '/<!-- wp:block\s+\{[^}]*"ref":(\d+)/', $content, $m ) ) {
			return $content;
		}
		foreach ( array_unique( $m[1] ) as $id ) {
			$pattern = get_post( (int) $id );
			if ( $pattern instanceof \WP_Post && 'wp_block' === $pattern->post_type ) {
				$content .= "\n" . self::with_synced_patterns( (string) $pattern->post_content, $depth - 1 );
			}
		}
		return $content;
	}

	/**
	 * Whether an active sidebar holds store markup: a WooCommerce widget, or
	 * a text, HTML or block widget with a WooCommerce shortcode or block.
	 * Sidebars print on pages outside the store, so such a widget needs the
	 * store's styles and add-to-cart script there.
	 */
	private static function widgets_use_store(): bool {
		if ( ! function_exists( 'wp_get_sidebars_widgets' ) ) {
			return false;
		}
		$sidebars = wp_get_sidebars_widgets();
		if ( ! is_array( $sidebars ) ) {
			return false;
		}
		$stored = array();
		foreach ( $sidebars as $sidebar => $widgets ) {
			if ( 'wp_inactive_widgets' === $sidebar || 0 === strpos( (string) $sidebar, 'orphaned_widgets' ) || ! is_array( $widgets ) ) {
				continue;
			}
			foreach ( $widgets as $id ) {
				if ( ! is_string( $id ) || ! preg_match( '/^(.+)-(\d+)$/', $id, $m ) ) {
					continue;
				}
				if ( 0 === strpos( $m[1], 'woocommerce_' ) ) {
					return true;
				}
				if ( ! in_array( $m[1], array( 'block', 'text', 'custom_html' ), true ) ) {
					continue;
				}
				if ( ! isset( $stored[ $m[1] ] ) ) {
					$stored[ $m[1] ] = get_option( 'widget_' . $m[1], array() );
				}
				$instance = is_array( $stored[ $m[1] ] ) ? ( $stored[ $m[1] ][ (int) $m[2] ] ?? null ) : null;
				$text     = is_array( $instance ) ? (string) ( $instance['content'] ?? $instance['text'] ?? '' ) : '';
				if ( self::content_uses_store( self::with_synced_patterns( $text, 2 ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Test seam: forget a rendered block between requests. */
	public static function reset(): void {
		self::$block_rendered        = false;
		self::$header_block_rendered = false;
	}
}
