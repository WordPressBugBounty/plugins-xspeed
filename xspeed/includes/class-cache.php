<?php
/**
 * Page cache engine.
 *
 * @package XSpeed
 */

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

/**
 * The page cache: what a page view runs is here; install, server rules,
 * purge, statistics and admin code is in Cache_Ops.
 *
 * Each method marked `@see Cache_Ops::name()` only calls the method of that
 * name in Cache_Ops, so its file loads the first time one of them runs. A
 * page view loaded the whole of this class, 600 KB of PHP, before (#1180).
 * Callers keep calling Cache.
 */
class Cache {

	/**
	 * Response header the generated server rules stamp themselves with, so a
	 * cache hit says which version of the rules served it. See
	 * rules_marker_expected() for what the value means.
	 */
	public const RULES_HEADER = 'X-XSpeed-Rules';

	/**
	 * Response header carrying the unix time the served HTML was generated.
	 *
	 * Free owns it on every path where PHP runs, and emits it from the same
	 * `filemtime()` of the file it is about to send: the drop-in stamps it in
	 * advanced-cache.php, and the template_redirect serve path stamps it in
	 * serve_not_modified(). The nginx and Apache static paths never emit it —
	 * no PHP runs there, so a consumer reads their `Last-Modified` instead.
	 *
	 * An add-on cannot supply this value, and edge_headers_for() strips it
	 * from the `xspeed_edge_cache_headers` result in every context rather
	 * than asking add-ons not to try. Nothing on the filter's side of the
	 * seam knows which file is being served: mark() resolves the filter with
	 * no file and no mtime, so an add-on has only time(), which is when the
	 * page was SERVED. A downstream purge verifier compares this stamp with
	 * the moment it asked for the purge, and a stamp that is always "now"
	 * makes every purge look like it worked — worse than sending nothing.
	 */
	public const BUILT_HEADER = 'X-XSpeed-Built';

	/**
	 * The headers that can grant an edge a lifetime: `Cache-Control`,
	 * `CDN-Cache-Control`, `Cloudflare-CDN-Cache-Control`,
	 * `Surrogate-Control`, `Edge-Control`. Matched on the header NAME.
	 *
	 * advanced-cache.php carries a copy of this and of the pattern below,
	 * because the class is not loaded when the drop-in runs. Change all four
	 * together; EdgeLifetimeEntryCapTest compares them.
	 */
	public const EDGE_LIFETIME_HEADER = '/(?:^|-)control$/i';

	/**
	 * A lifetime directive inside one of those headers, and its seconds.
	 * See cap_edge_lifetime().
	 */
	public const EDGE_LIFETIME_DIRECTIVE = '/(?<![\w-])(max-age|s-maxage)\s*=\s*"?(\d+)"?/i';

	/** Map of rules hash => the settings fingerprint that produced it. */
	public const RULES_INPUTS_OPTION = 'xspeed_rules_inputs';

	/**
	 * User meta holding {hash, at}: the rules version this admin says they
	 * pasted into the server config. See rules_copied().
	 */
	public const RULES_COPIED_META = 'xspeed_nginx_rules_copied';

	/** How many rules versions the map above remembers. */
	protected const RULES_INPUTS_KEPT = 10;

	/**
	 * Output-buffer nesting level at which we opened our cache buffer, so
	 * `close_buffer()` can flush ONLY our buffer and never disturb a buffer
	 * another plugin pushed on top of (or below) ours.
	 *
	 * @var int|null
	 */
	private static $buffer_level = null;

	/**
	 * Bytes freed by the current sweep, accumulated by sweep_delete().
	 *
	 * A counter rather than a return value because the two sweeps that free
	 * the bytes — the flat glob loop and the recursive static walk — already
	 * report a FILE count, and `wp xspeed purge` needs both numbers from a
	 * single pass. Re-walking the tree to size it would double the I/O on
	 * exactly the caches large enough for the number to matter.
	 *
	 * @var int
	 */
	protected static $sweep_bytes = 0;

	/** A surviving page must keep a security migration pending. */
	protected static bool $sweep_complete = true;

	/**
	 * Whether the last `purge_type( 'page' )` removed every cached page it
	 * found. False when a page survived its delete or a directory could not
	 * be read, so the caller can report the purge as incomplete.
	 *
	 * @var bool
	 */
	protected static bool $last_page_purge_complete = true;

	/** @see Cache_Ops::last_page_purge_complete() */
	public static function last_page_purge_complete(): bool {
		return Cache_Ops::last_page_purge_complete();
	}

	/**
	 * The `X-XSpeed-Cache` value decided for this request, and — when the
	 * decision was BYPASS — the slug of the gate that made it.
	 *
	 * Recorded as well as sent so unit tests (CLI SAPI, where header() is a
	 * no-op and headers_sent() is meaningless) can assert on the decision.
	 *
	 * @var string
	 */
	private static $status_header = '';
	private static $bypass_reason = '';

	/**
	 * Edge/CDN headers decided for this request, after sanitising.
	 *
	 * Same reason as $status_header: header() cannot be observed from the CLI
	 * SAPI, so the pairs we sent are recorded here too.
	 *
	 * @var array<string,string>
	 */
	protected static $edge_headers = array();

	/**
	 * This entry's edge headers when they differ from the site-wide bake,
	 * resolved once per store. Null until asked.
	 *
	 * @var array<string,string>|null
	 */
	private static $per_entry_edge = null;

	/**
	 * Cache key whose write was deferred to shutdown because a render-time
	 * translation plugin's buffer wraps ours. Null on every ordinary request.
	 *
	 * @var string|null
	 */
	private static $deferred_key = null;

	/**
	 * Page HTML collected by the outer capture buffer, for the deferred
	 * write. It holds the bytes as they left every buffer above ours, which
	 * is what the visitor received.
	 *
	 * @var string
	 */
	private static $translated_output = '';

	/**
	 * Nesting level of the outer capture buffer, or null when this request
	 * did not open one.
	 *
	 * @var int|null
	 */
	private static $outer_capture_level = null;

	/**
	 * Set once the request is known not to need the captured copy, so the
	 * capture buffer passes bytes through without keeping a second copy of
	 * the page. (#768)
	 *
	 * @var bool
	 */
	private static $capture_stopped = false;

	/**
	 * Set when something cleaned or discarded the capture buffer. What we
	 * collected is then not what the visitor received, so the deferred
	 * write declines.
	 *
	 * @var bool
	 */
	private static $capture_cleaned = false;

	/**
	 * Did maybe_start_cache() find another plugin's buffer between the
	 * capture buffer and ours? Its callback rewrites the page after
	 * finalize_buffer() has run, so the write has to wait. (#768)
	 *
	 * @var bool
	 */
	private static $defer_write = false;

	/**
	 * Were the deferred bytes already filtered, minified and signed on the
	 * way out? True when finalize_buffer() had the whole page in one chunk.
	 * The deferred writer then must not sign them again.
	 *
	 * @var bool
	 */
	private static $deferred_sent_finished = false;

	/**
	 * Did finalize_buffer() run to completion on this request?
	 *
	 * The deferred translated write runs as a PHP shutdown function, which
	 * fires after a `wp_die()` or a bare `exit()` exactly as it does after a
	 * clean render. Only finalize_buffer() sets this, and only at the point
	 * where it has the full buffer in hand — so an aborted render leaves it
	 * false and the writer declines rather than caching a truncated page
	 * under the real key.
	 *
	 * @var bool
	 */
	private static $render_completed = false;

	/**
	 * Minifier::purge_stamp() when this request's cache buffer opened.
	 *
	 * A render names its minified and combined files while it runs and is
	 * stored when it ends. A purge that deletes those files in between would
	 * otherwise leave a stored page linking files that are gone, for the
	 * whole TTL. The stamp changes whenever such a purge deletes anything, so
	 * a different value at store time means "do not store this one".
	 *
	 * Null when maybe_start_cache() opened no buffer. A direct call (tests,
	 * add-ons) has nothing to compare against and stores as before.
	 *
	 * @var string|null
	 */
	private static $asset_stamp_at_open = null;

	/**
	 * The snapshot above, carried to the deferred (translated) writer.
	 *
	 * @var string|null
	 */
	private static $deferred_asset_stamp = null;

	/**
	 * Hooks that get an argument-aware handler instead of a blanket purge.
	 *
	 * Each fires on an ordinary visitor action — an order, a review, a
	 * registration — where purge_all() cannot see WHAT changed and so wiped
	 * the whole cache on every one. They are re-bound further down to
	 * handlers that inspect the payload first.
	 *
	 * Listed here so the generic invalidation loop skips them. It binds a
	 * closure (to name the cause), and a closure cannot be unbound by the
	 * remove_action() pairs below — binding one would leave the coarse purge
	 * running alongside its replacement and silently undo #243.
	 */
	private const TARGETED_INVALIDATION_HOOKS = array(
		'save_post',
		'before_delete_post',
		'trashed_post',
		'comment_post',
		'wp_set_comment_status',
		'user_register',
		'profile_update',
	);

	public function __construct() {
		/**
		 * When the page-cache output buffer opens.
		 *
		 * Filterable because buffer ORDER decides what gets cached. PHP's
		 * output buffers are LIFO: the last one opened is innermost, and its
		 * callback runs first. A render-time translation plugin that opens
		 * an outer buffer therefore translates AFTER we have already captured
		 * and cached the raw HTML — see translation_buffer_compat().
		 *
		 * @param string $hook     Hook to open the buffer on.
		 * @param int    $priority Priority for that hook.
		 */
		$hook     = (string) apply_filters( 'xspeed_cache_buffer_hook', 'template_redirect' );
		$priority = (int) apply_filters( 'xspeed_cache_buffer_priority', 0 );
		add_action( $hook, array( $this, 'maybe_start_cache' ), $priority );

		// Open one buffer OUTSIDE every buffer another plugin opens on
		// `init` or later, so the deferred write can store the page as the
		// visitor received it. TranslatePress opens on `init` priority 0,
		// ShortPixel's WebP "Global" delivery on `init` too, so we take a
		// negative priority. See open_outer_capture(). (#768)
		add_action(
			'init',
			array( __CLASS__, 'open_outer_capture' ),
			(int) apply_filters( 'xspeed_translation_outer_buffer_priority', -100 )
		);

		// Events that should invalidate cached output. Beyond posts/comments,
		// this covers user and term changes — the REST cache can serve
		// /wp/v2/users, /wp/v2/categories, /wp/v2/tags, and these also affect
		// rendered author bylines / term-archive pages. Without them, an edit
		// left the matching endpoint (and archives) stale for the full TTL.
		// (FBS-82408)
		$invalidate_hooks = array(
			'save_post', 'before_delete_post', 'trashed_post',
			'comment_post', 'wp_set_comment_status',
			'switch_theme', 'activated_plugin', 'deactivated_plugin',
			// Users → /wp/v2/users + author archives.
			'profile_update', 'user_register', 'deleted_user',
			// Terms → /wp/v2/{taxonomy} + term archives.
			'created_term', 'edited_term', 'delete_term',
			// Menu structure changes (reorder, rename, assign to a location)
			// fire only here — the per-item `nav_menu_item` save_post does
			// not cover them. (#270 regression)
			'wp_update_nav_menu',
		);
		foreach ( $invalidate_hooks as $hook ) {
			// Name the hook in the cause rather than binding purge_all bare.
			// Bound bare, WordPress passes the action's own first argument
			// into $cause — a term id, a user id, a menu id — so the activity
			// feed read "Cache purged (12)" and told the user nothing about
			// what happened. (#270 QA round 2)
			//
			// The four hooks that get an argument-aware handler below
			// (save_post, comment_post, user_register, profile_update) are
			// deliberately NOT wired here: a closure cannot be unbound by
			// remove_action(), so binding one would leave the coarse purge in
			// place alongside its replacement and silently undo #243. Skipping
			// them is equivalent — each is re-added with its own handler, and
			// each of those names its own cause.
			if ( in_array( $hook, self::TARGETED_INVALIDATION_HOOKS, true ) ) {
				continue;
			}
			add_action(
				$hook,
				static function () use ( $hook ): void {
					self::purge_all(
						'hook:' . $hook,
						null,
						self::invalidation_for_hook( $hook )
					);
				}
			);
			// No purge_minified() here. Minified and combined files are named
			// by content, so a render after this purge links the same names
			// when nothing changed and new names when something did. Deleting
			// them only opened a window where cached and in-flight pages link
			// files that are gone, and on a network it took every subsite's
			// files with it.
		}

		// Updating a plugin, theme or core changes the markup and the assets
		// a page is built from, but fires NONE of the hooks above: WordPress
		// does not deactivate and reactivate a plugin to update it, so
		// `activated_plugin` never runs and the cached HTML survives the
		// update untouched for the whole TTL — up to 7 days on the Aggressive
		// preset, 30 at the maximum.
		//
		// The stale copy is not merely old, it is wrong in a way the user
		// cannot see the cause of: they update a plugin to get a fix, the
		// cache keeps serving the pre-fix HTML, and the update looks like it
		// did nothing. Minified assets do regenerate on their own (they are
		// named by content), which makes it worse rather than better — the
		// cached pages still link the PREVIOUS names.
		//
		// Purge unconditionally on any completed update. Scoping it to
		// "plugins that enqueue front-end assets" is not knowable here, and a
		// cold cache after an update is the cheaper mistake. (#269)
		add_action( 'upgrader_process_complete', array( __CLASS__, 'purge_after_upgrade' ), 10, 2 );
		// The replacement signal has to outlive OUR listener: add-ons read it
		// through upgrade_replaced_code() from their own priority-10 callbacks,
		// and consuming it inside purge_after_upgrade() meant whoever
		// registered second saw false. Cleared at the END of the dispatch
		// instead, once every listener has had its turn.
		//
		// Depth-counted, because this action NESTS. Core hangs
		// Language_Pack_Upgrader::async_upgrade() on it at priority 20
		// (wp-admin/includes/admin-filters.php), and that runs a whole
		// upgrader of its own, which fires this same action again. A flat
		// reset therefore fired while the OUTER dispatch was still running —
		// on any site with pending translations — and every listener after
		// priority 20 read the cleared signal as false. Which is the bug this
		// pair exists to fix, back again and harder to see. (#303)
		add_action( 'upgrader_process_complete', array( __CLASS__, 'note_upgrade_dispatch' ), PHP_INT_MIN );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'forget_cleared_destination' ), PHP_INT_MAX );
		// WordPress labels an upload-and-replace as an INSTALL, so the action
		// alone cannot tell "added beside nothing" from "replaced live code".
		// This filter fires only when the upgrader removed an existing copy,
		// which is exactly the difference. Registered as a filter listener
		// that returns its input untouched. (#303)
		add_filter( 'upgrader_clear_destination', array( __CLASS__, 'note_cleared_destination' ), 10, 4 );
		// …but `upgrader_clear_destination` fires whenever the upgrader was
		// ASKED to clear, not only when it removed something:
		// WP_Upgrader::clear_destination() returns true early when the
		// destination does not exist. Looked at before the delete, while the
		// old copy is still on disk. (#303)
		//
		// PHP_INT_MAX, because the folder name is only final once every other
		// listener has had its turn. Update libraries that normalise
		// `plugin-1.2.3/` to `plugin/` (Plugin Update Checker, EDD Software
		// Licensing, GitHub-sourced zips) rename the extracted directory on
		// this same filter at priority 10 or later, and core derives the real
		// destination from the FILTERED source. Measured at 10, a genuine
		// replacement read as "nothing was there" and the stale cache stayed.
		// note_cleared_destination() cross-checks the folder core actually
		// cleared against the one measured here, for a renamer that runs
		// later still. (#407 QA)
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'note_destination_state' ), PHP_INT_MAX, 4 );
		// Unattended auto-updates are the case that matters most here: they
		// land overnight with nobody around to purge by hand, which is the
		// exact scenario the stale cache goes undiagnosed in. WordPress fires
		// this INSTEAD of a per-item upgrader_process_complete for some
		// background runs. Its payload is a results array keyed by type
		// rather than a hook_extra, so it needs its own handler — passing it
		// to purge_after_upgrade() landed it in the unused $upgrader slot and
		// left $type empty, which read as "invalidating" and purged the whole
		// cache for a language-pack-only run. Matches what LiteSpeed binds.
		// (#298)
		add_action( 'automatic_updates_complete', array( __CLASS__, 'purge_after_auto_updates' ), 10, 1 );
		// A Customizer publish changes theme mods, Additional CSS, the site
		// identity and widget areas, so markup and inline CSS change on every
		// page. It fires none of the hooks above. theme_mods_* is an ordinary
		// option, and Additional CSS is a non-viewable `custom_css` post that
		// the save_post gate rightly ignores. Without this, cached pages kept
		// the old header, colours and custom CSS for the whole TTL.
		add_action( 'customize_save_after', array( __CLASS__, 'on_customize_save' ), 10, 0 );
		// A theme's own options screen writes one option and fires none of
		// the hooks above. Divi's Theme Options save also deletes all of its
		// static CSS under et-cache/, so cached pages kept linking files that
		// were gone and lost their layout. Additional CSS saved outside the
		// Customizer (Divi's Custom CSS field, or any other call to
		// wp_update_custom_css_post()) is a `custom_css` post, which the
		// save_post gate skips as non-viewable. (#764)
		add_action( 'updated_option', array( __CLASS__, 'on_presentation_option_change' ), 10, 1 );
		add_action( 'save_post_custom_css', array( __CLASS__, 'on_custom_css_save' ), 10, 2 );
		// Adding, removing or editing a widget on the Widgets screen (classic
		// or block) only writes options: `sidebars_widgets` for which widget
		// sits where, `widget_<type>` for its settings. No hook above fires,
		// so the sidebar on every cached page stayed as it was until expiry.
		add_action( 'update_option_sidebars_widgets', array( __CLASS__, 'on_widgets_change' ), 10, 0 );
		add_action( 'add_option_sidebars_widgets', array( __CLASS__, 'on_widgets_change' ), 10, 0 );
		add_action( 'updated_option', array( __CLASS__, 'on_widget_option_change' ), 10, 1 );
		// …except the four hooks above that fire on ordinary visitor actions.
		// Attached bare, purge_all() can't see WHAT changed, so on a store
		// every order, every product review and every checkout
		// account-creation wiped 100% of the cache — all anonymous happy-path
		// actions, so the cache never reached steady state (#243). Measured:
		// 3 orders across 36 pageviews took the hit rate from 83% to 50% and
		// the average response from 23ms to 57ms.
		//
		// HPOS does NOT help: WooCommerce still writes a
		// `shop_order_placehold` row into wp_posts to reserve the order ID,
		// so save_post fires either way. The gate therefore keys on POST-TYPE
		// VIEWABILITY, not on storage mode — which fixes both modes at once,
		// and generalises to Flamingo (#229) and Tutor LMS (#231) too.
		remove_action( 'save_post', array( __CLASS__, 'purge_all' ) );
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 10, 2 );
		// Bracket every post save, so a WooCommerce product save that runs
		// inside one (wp-admin's Update) can tell on_save_post() is about to
		// clear the whole site for the same product. See purge_product().
		add_action( 'save_post', array( __CLASS__, 'on_post_save_start' ), 0, 2 );
		add_action( 'save_post', array( __CLASS__, 'on_post_save_end' ), PHP_INT_MAX, 1 );
		// The narrow purge runs here, after the REST API has set the terms
		// (it sets them after `save_post`), with the post as it was before.
		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_after_insert_post' ), 10, 4 );
		add_action( 'shutdown', array( __CLASS__, 'flush_pending_saves' ), 1, 0 );
		add_action( 'update_option_sticky_posts', array( __CLASS__, 'on_sticky_posts_change' ), 10, 2 );
		// The first sticky post on a site creates the option instead.
		add_action( 'add_option_sticky_posts', array( __CLASS__, 'on_sticky_posts_added' ), 10, 2 );
		add_action( 'pre_post_update', array( __CLASS__, 'on_pre_post_update' ), 10, 2 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_post_removed' ), 10, 2 );
		add_action( 'trashed_post', array( __CLASS__, 'on_post_removed' ), 10, 2 );
		// wp_delete_post() hands an attachment to wp_delete_attachment() and
		// returns BEFORE before_delete_post fires, so deleting media reached
		// neither hook above. Attachment pages are public and media appears in
		// galleries, so that left cached pages showing a file that is gone.
		// (dev caught this via `deleted_post`, which this branch replaced.)
		add_action( 'delete_attachment', array( __CLASS__, 'on_post_removed' ), 10, 2 );

		remove_action( 'comment_post', array( __CLASS__, 'purge_all' ) );
		add_action( 'comment_post', array( __CLASS__, 'on_comment_post' ), 10, 3 );
		add_action( 'wp_set_comment_status', array( __CLASS__, 'on_comment_status' ), 10, 2 );

		remove_action( 'user_register', array( __CLASS__, 'purge_all' ) );
		add_action( 'user_register', array( __CLASS__, 'on_user_change' ) );

		remove_action( 'profile_update', array( __CLASS__, 'purge_all' ) );
		add_action( 'profile_update', array( __CLASS__, 'on_user_change' ) );

		// Product data lives in post meta and lookup tables, NOT in wp_posts,
		// so WC_Product_Data_Store_CPT::update() takes a direct $wpdb->update()
		// branch and save_post never fires. Anchoring invalidation on
		// save_post therefore missed 100% of commerce-relevant mutations: a
		// REST price change, wc_update_product_stock(), a CLI ->save(), and
		// every scheduled sale start/end left the product page, the shop and
		// the category archives serving the old price and stock for the full
		// lifetime — the store quoting one price and charging another (#242).
		//
		// This MUST ship with the gate above: once orders stop purging
		// everything, the accidental invalidation that was masking this
		// disappears, and an order that reduces stock would leave the product
		// page stale.
		if ( class_exists( 'WooCommerce' ) ) {
			foreach ( array( 'woocommerce_update_product', 'woocommerce_new_product' ) as $wc_hook ) {
				add_action( $wc_hook, array( __CLASS__, 'on_product_saved' ) );
			}
			// wc_update_product_stock() writes the stock with SQL, saves the
			// product (which fires woocommerce_update_product above), then
			// fires *_set_stock. The *_before_set_stock actions open that
			// write, so the *_set_stock that closes it can tell the save
			// inside it already purged. With `$updating` set it skips the
			// save, and *_set_stock is then the only purge.
			add_action( 'woocommerce_product_before_set_stock', array( __CLASS__, 'on_product_stock_write' ) );
			add_action( 'woocommerce_variation_before_set_stock', array( __CLASS__, 'on_product_stock_write' ) );
			add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_product_stock_set' ) );
			add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_product_stock_set' ) );
			add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'purge_product' ) );
			add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'purge_product' ) );
		}

		add_action( 'update_option_xspeed_options', array( __CLASS__, 'on_settings_change' ), 10, 2 );

		// …and the same for every PER-MODULE option. The handler above only
		// ever watched the legacy `xspeed_options` blob, but every module has
		// since migrated to its own `xspeed_module_<slug>` option and no hook
		// followed — so changing Minify HTML, Lazy Load, Remove Query Strings
		// etc. left the cached HTML untouched until the TTL expired (24h by
		// default) and the feature read as broken. (#205)
		//
		// One central listener rather than a hook per module: it covers Pro
		// modules with no cross-repo change, and a new module can't forget to
		// wire it up.
		add_action( 'updated_option', array( __CLASS__, 'on_module_settings_change' ), 10, 1 );
		// `added_option` matters as much as `updated_option`: on a fresh install
		// a module's option doesn't exist yet, so the FIRST save of every panel
		// goes through add_option() and would otherwise skip the purge — the
		// original bug surviving one save per module. `deleted_option` covers a
		// reset-to-defaults, which changes rendered HTML just as much. (#205)
		add_action( 'added_option', array( __CLASS__, 'on_module_settings_change' ), 10, 1 );
		add_action( 'deleted_option', array( __CLASS__, 'on_module_settings_change' ), 10, 1 );

		add_action( 'admin_bar_menu', array( $this, 'admin_bar_purge' ), 100 );
		add_action( 'admin_post_xspeed_purge', array( $this, 'handle_admin_bar_purge' ) );
	}

	/** @see Cache_Ops::on_settings_change() */
	public static function on_settings_change( $old, $new ) {
		return Cache_Ops::on_settings_change( $old, $new );
	}

	/**
	 * Modules whose settings cannot change rendered HTML, so a write to them
	 * doesn't warrant throwing away the page cache.
	 *
	 * The safe default is to purge: a module is listed here only when it is
	 * clearly incapable of altering front-end output (diagnostics, the MCP
	 * server, licensing/telemetry surfaces). When in doubt, leave it off the
	 * list — a needless purge costs a re-render, a missed one makes the
	 * feature look broken. (#205)
	 *
	 * @return string[] Module slugs.
	 */
	public static function non_rendering_modules(): array {
		return (array) apply_filters(
			'xspeed_non_rendering_modules',
			array(
				'mcp',            // AI endpoint — no front-end output.
				'health',         // diagnostics only.
				'support',        // support snapshot.
				'score',          // PageSpeed/GTmetrix runner.
				'migration',      // one-shot importer.
				'settings',       // import/export surface.
				'cache-coverage', // read-only reporting.
				'ai-privacy',     // consent flags for AI surfaces.
				'database',       // DB cleanup schedule — no HTML impact.
				'preloader',      // crawl schedule and batch size; purging empties what it fills (#757).
				// Pro slugs — listed by name rather than by asking Pro, so
				// Free stays unaware of it. A Pro module absent here simply
				// purges, which is the safe default.
				'license',
				'pro_status',
				'analytics',
				'performance-health',
				'recommendations',
				'ai-provider',
				'migration-pro',
			)
		);
	}

	/**
	 * Purge when ANY module's settings option is written. (#205)
	 *
	 * Bound to `updated_option`, `added_option` and `deleted_option` — all three
	 * fire for every option on the site, so the prefix test comes first and is
	 * the cheap path for the ~99% of writes that aren't ours. All three pass the
	 * option name first, which is why this can't hook purge_all() directly:
	 * that takes $cause first, so every purge would be filed under a cause
	 * literally named "xspeed_module_minify".
	 *
	 * @param string $option Option name that was just written or removed.
	 */
	public static function on_module_settings_change( $option ): void {
		$option = (string) $option;
		$prefix = Settings_Manager::OPTION_PREFIX;
		if ( 0 !== strpos( $option, $prefix ) ) {
			return;
		}

		$slug = substr( $option, strlen( $prefix ) );
		if ( '' === $slug || in_array( $slug, self::non_rendering_modules(), true ) ) {
			return;
		}

		// Guard against re-entry: purge_all() can write options of its own (stats, timestamps), and a nested purge would
		// both waste work and risk recursing through this same hook.
		static $purging = false;
		if ( $purging ) {
			return;
		}
		$purging = true;

		self::purge_all( 'settings change' );

		$purging = false;
	}

	/**
	 * Stamp the request's cache decision on the response.
	 *
	 * `X-XSpeed-Cache` was only ever written on the serve-from-cache paths,
	 * so a miss and a deliberate bypass both came back with no header at all
	 * — indistinguishable from a `curl -I`, the first thing anyone reaches
	 * for when a site "isn't caching" (issue #10). The reason slug rides
	 * along on `X-XSpeed-Reason`, but only under WP_DEBUG so production
	 * responses stay clean. Slugs are fixed per gate — never the matched
	 * pattern, cookie or user-agent, which would echo request input back.
	 *
	 * @param string   $value         HIT (php) | MISS | BYPASS.
	 * @param string   $reason        Fixed slug naming the gate, for BYPASS only.
	 * @param int|null $lifetime_left On a HIT, the seconds the served entry has
	 *                                left when it has a lifetime of its own;
	 *                                null when it follows the site's. See
	 *                                entry_lifetime_left().
	 */
	private static function mark( string $value, string $reason = '', ?int $lifetime_left = null ): void {
		self::$status_header = $value;
		self::$bypass_reason = $reason;
		self::$edge_headers  = array();

		// A served-from-cache response may carry edge/CDN headers an add-on
		// contributes — `CDN-Cache-Control`, `Cache-Tag` and friends. Only a
		// HIT resolves them here. A BYPASS never does: the response was
		// deliberately excluded from our cache, so telling a CDN to hold it
		// for a month would cache at the edge exactly what we refused to
		// cache here. A MISS never does either, stored or not: it is the
		// first render, and the one most likely to be replaced once critical
		// CSS and unused CSS have been generated. Pinning it at the edge pins
		// the version xSpeed is about to improve on. The edge caches from the
		// first HIT instead — one render later, and the right one.
		//
		// Resolved before the headers_sent() guard so the decision is
		// recorded (and observable in tests) even on a request that can no
		// longer send headers; only the emission below is conditional.
		if ( 'HIT' === self::edge_status( $value ) ) {
			self::$edge_headers = self::edge_headers_for( 'HIT' );
		}

		// Every status, not just a HIT. A page we declined to cache is the
		// one an edge most needs telling about: it goes out naked today, and
		// a CDN that stores HTML by default keeps somebody's cart.
		//
		// Resolved before the headers_sent() guard so the decision is
		// recorded (and observable in tests) even on a request that can no
		// longer send headers; only the emission below is conditional.
		Edge_Hold_Health::begin_mark();
		try {
			self::$edge_headers = self::edge_headers_for( self::edge_status( $value ), 'request', $reason );

			// The same countdown the drop-in applies to this entry, so the two
			// PHP serve paths tell the edge the same thing about one page.
			if ( null !== $lifetime_left && 'HIT' === self::edge_status( $value ) ) {
				self::$edge_headers = self::cap_edge_lifetime( self::$edge_headers, $lifetime_left );
			}
		} finally {
			Edge_Hold_Health::end_mark( self::$edge_headers, self::edge_status( $value ) );
		}

		if ( headers_sent() ) {
			return;
		}
		header( 'X-XSpeed-Cache: ' . $value );
		if ( '' !== $reason && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			header( 'X-XSpeed-Reason: ' . $reason );
		}
		foreach ( self::$edge_headers as $name => $val ) {
			header( $name . ': ' . $val );
		}
	}

	/**
	 * Normalize an `X-XSpeed-Cache` value to the vocabulary the edge seam
	 * speaks.
	 *
	 * The header value carries which layer served the page (`HIT (php)`,
	 * `HIT (nginx)`, `HIT (static)`); nothing deciding what to tell a CDN
	 * cares, and making a caller match on three spellings of one outcome is
	 * how a rule ends up applied on two paths out of three.
	 */
	private static function edge_status( string $value ): string {
		return 0 === strpos( $value, 'HIT' ) ? 'HIT' : $value;
	}

	/** @see Cache_Ops::rules_hash() */
	protected static function rules_hash( array $lines ): string {
		return Cache_Ops::rules_hash( $lines );
	}

	/** @see Cache_Ops::with_rules_marker() */
	protected static function with_rules_marker( array $lines, array $templates, int $at ): array {
		return Cache_Ops::with_rules_marker( $lines, $templates, $at );
	}

	/** @see Cache_Ops::rules_marker_expected() */
	public static function rules_marker_expected(): string {
		return Cache_Ops::rules_marker_expected();
	}

	/** @see Cache_Ops::extract_rules_marker() */
	public static function extract_rules_marker( string $source ): string {
		return Cache_Ops::extract_rules_marker( $source );
	}

	/** @see Cache_Ops::rules_inputs() */
	public static function rules_inputs(): array {
		return Cache_Ops::rules_inputs();
	}

	/** @see Cache_Ops::remember_rules_inputs() */
	protected static function remember_rules_inputs( string $hash, array $inputs ): void {
		Cache_Ops::remember_rules_inputs( $hash, $inputs );
	}

	/** @see Cache_Ops::changed_rules_inputs() */
	protected static function changed_rules_inputs( string $observed, array $current ): array {
		return Cache_Ops::changed_rules_inputs( $observed, $current );
	}

	/** @see Cache_Ops::rules_state() */
	public static function rules_state( array $probe ): array {
		return Cache_Ops::rules_state( $probe );
	}

	/** @see Cache_Ops::rules_copied() */
	public static function rules_copied(): ?array {
		return Cache_Ops::rules_copied();
	}

	/** @see Cache_Ops::remember_rules_copied() */
	public static function remember_rules_copied( string $hash ): ?array {
		return Cache_Ops::remember_rules_copied( $hash );
	}

	/** @see Cache_Ops::is_rules_hash() */
	public static function is_rules_hash( string $hash ): bool {
		return Cache_Ops::is_rules_hash( $hash );
	}

	/** Record a bypass gate and answer "don't cache" in one statement. */
	protected static function bypass( string $reason ): bool {
		self::mark( 'BYPASS', $reason );
		return false;
	}

	/** The X-XSpeed-Cache value decided for this request ('' if none yet). */
	public static function status_header(): string {
		return self::$status_header;
	}

	/** The bypass gate slug for this request ('' unless BYPASS). */
	public static function bypass_reason(): string {
		return self::$bypass_reason;
	}

	/** @see Cache_Ops::edge_headers() */
	public static function edge_headers(): array {
		return Cache_Ops::edge_headers();
	}

	/**
	 * Bypass gates that do NOT ask a cache in front of us to stand down.
	 *
	 * Every other slug does. The split is the reason this reads the gate
	 * rather than the status: a bypass usually means "this response is
	 * personal, or someone decided this page is never stored", and an edge
	 * holding one of those does precisely what we refused to do. These two
	 * mean something else.
	 *
	 * `cache-disabled` is the user switching OUR page cache off. Nothing
	 * about the page became personal. Sending `no-store` on every page of a
	 * site whose owner chose a different cache would make a local toggle a
	 * site-wide side effect on infrastructure we do not own.
	 *
	 * `non-frontend` is admin, REST, cron and AJAX. Not ours to describe:
	 * WordPress already nocaches admin, and a REST caller sets its own
	 * policy.
	 */
	private const HOLD_EXEMPT_BYPASS = array( 'cache-disabled', 'non-frontend' );

	/**
	 * Bypass gates that describe the SHAPE of the request rather than the
	 * visitor or the page.
	 *
	 * These still hold, but only once we have evidence of an edge — the same
	 * bar a MISS has to clear. The difference matters because the default
	 * excluded-URL list contains `/feed/`, the sitemap and `/wp-json/`, and
	 * `query-param` catches `?lang=fr`, `?paged=2`, and every page of a
	 * plain-permalink site.
	 *
	 * xSpeed refuses those because IT cannot key on a query string, not
	 * because the response is private. A CDN keys on the full URL and caches
	 * them correctly. Holding them unconditionally would have meant every
	 * default install stopped its feed and sitemap being edge-cached — a
	 * performance regression shipped to sites that never had a CDN in the
	 * first place, in the name of protecting them from one.
	 *
	 * The gates left out of this list are about the visitor (`logged-in`,
	 * `excluded-cookie`, `no-cache-cookie`) or are somebody stating outright that this page is
	 * never to be stored (`donotcachepage`, `post-excluded`, `filtered`).
	 * Those hold whether or not we can see an edge.
	 */
	private const REQUEST_SHAPE_BYPASS = array( 'query-param', 'non-get', 'user-agent' );

	/**
	 * Default exclusions that are about the site's plumbing, not its content.
	 *
	 * `excluded-url` covers two unlike things. The default list carries
	 * `/cart`, `/checkout`, `/my-account` and `/wp-login` — personal pages,
	 * and the reason this feature exists. It also carries the entries below:
	 * feeds, sitemaps, the REST root, the front controller. Those are public,
	 * cacheable, and hammered by pollers; a CDN keys on the full URL and
	 * serves them correctly, so telling it to stop is a cost with no benefit.
	 *
	 * Matched as exact strings against the stored list, never as patterns
	 * against the path. Three bugs came out of doing it the other way round:
	 * `strpos( $uri, '/feed' )` matched `/my-account/feedback/`, reading the
	 * whole URI let `/cart/?utm_source=/feed/` disguise a cart as a feed, and
	 * a bare `index.php` — which is in this list, and which every URL contains
	 * on an "almost pretty" permalink site — made every page on such a site
	 * look personal. Comparing the LIST ENTRY rather than the path cannot make
	 * any of those mistakes, and it keeps a pattern the site owner added
	 * themselves on the personal side where it belongs.
	 */
	private const STRUCTURAL_EXCLUSIONS = array(
		'/wp-json/',
		'/xmlrpc.php',
		'~wp-.*\.php',
		'/feed/',
		'index.php',
		'/robots.txt',
		// Both spellings, and no entry here is ever retired. This is a
		// RECOGNITION list, not a source of truth: it is matched against
		// whatever the site has STORED, and a site that saved its settings
		// before `~sitemap(_index)?\.xml` was widened to `sitemaps?` (for
		// SEOPress, which ships sitemaps.xml) still has the old string in
		// its option row. Dropping the old spelling when the default moved
		// would read every upgraded site's sitemap exclusion as somebody's
		// personal data and hold sitemaps off the CDN — the bug this whole
		// predicate exists to prevent, reintroduced by a rename.
		'~sitemaps?(_index)?\.xml',
		'~sitemap(_index)?\.xml',
	);
	/**
	 * Header names no edge instruction may ever carry.
	 *
	 * These describe the transfer, not the caching policy, and one wrong
	 * value from a settings field is a white screen rather than a missing
	 * optimization.
	 */
	private const NEVER_AN_EDGE_HEADER = array(
		'content-length',
		'content-encoding',
		'content-type',
		'transfer-encoding',
		'set-cookie',
		'location',
		'x-xspeed-cache',
		'x-xspeed-edge-hold',
		// `X-XSpeed-Built` says when THIS PAGE's HTML was generated, which is
		// what a downstream verifier compares against the moment it asked for
		// a purge. Free owns it and never takes it from a filter, in any
		// context — see the BUILT_HEADER docblock.
		//
		// Under `bake` a supplied value would be frozen into an artifact and
		// report when the artifact was written: identical on every page and
		// never moving. Under `request` it is no better, because the filter
		// runs from mark() with no file and no mtime in reach, so the only
		// value anything can produce there is time() — the moment of the
		// SERVE, not of the build. Both make every purge check pass.
		//
		// Free stamps the real value where it has the file: the drop-in and
		// serve_not_modified(), both from filemtime(). The static serve paths
		// run no PHP and carry no stamp at all; their `Last-Modified` is read
		// instead.
		'x-xspeed-built',
	);

	/**
	 * Reasons that hold the edge off even when we detected nothing in front.
	 *
	 * `none` confidence means no evidence of a proxy, which is not proof
	 * there is none — a transparent proxy and a host page cache both leave
	 * the request untouched. So the question is what a wasted header costs
	 * against what a missed one does, and the answer differs by reason.
	 *
	 * These two are correctness failures. A cart page stored by something we
	 * could not see is the defect this exists to fix, and a mobile-split page
	 * served to the wrong device is a wrong page rather than a slow one.
	 * Ninety bytes on a response that was never cacheable is a cheap premium.
	 *
	 * `miss` and `pending` are performance hedges, and a hedge against a
	 * cache that does not exist is noise on every first render. Skipping them
	 * has a second benefit: because per_entry_edge_headers() compares `store`
	 * against `bake`, a `pending` hold that never fires leaves the two
	 * agreeing, which keeps the page on the static tree.
	 *
	 * `query-variant` waits for evidence as well. It is about purges. An edge
	 * keeps a separate copy for every query string, and a purge of the plain
	 * URL never reaches them. With no edge in front there are no copies.
	 */
	private const HOLD_WITHOUT_EVIDENCE = array( 'bypass', 'mobile-split', 'markdown', 'cart-vary' );

	/**
	 * True only while query_variant_edge_headers() bakes the drop-in's
	 * answer for a URL no purge names.
	 *
	 * A bake has no request to read, so this is how it asks "what if this
	 * HIT carried a param no purge names?". The drop-in answers that for
	 * itself, per request. Never true outside that one call.
	 *
	 * @var bool
	 */
	protected static $baking_query_variant = false;

	/**
	 * True only while edge_device_dropin() bakes the drop-in's answer for a
	 * HIT without the edge's device signal. Never true outside that call.
	 *
	 * @var bool
	 */
	protected static $baking_device_hold = false;

	/**
	 * Evidence file: a cacheable request came through Cloudflare without
	 * `CF-Device-Type` while the keying filter said yes. Sits next to the
	 * cache files, where the drop-in reads and writes it too.
	 */
	public const EDGE_DEVICE_UNKEYED_FLAG = '.edge-device-unkeyed';

	/** Seconds that evidence blocks trust in the edge's device signal. */
	public const EDGE_DEVICE_UNKEYED_FOR = 600;

	/**
	 * True once wp_is_mobile() answered for a request that carries the
	 * edge's device signal without trusting it, most often because it ran
	 * before the add-on hooked the keying filter. The page was then built by
	 * the origin's answer, so the request stays untrusted to the end and is
	 * stored and held as the origin's copy. Per request; reset_edge_render()
	 * clears it.
	 *
	 * @var bool
	 */
	protected static $edge_render_untrusted = false;

	/**
	 * Is a module still going to change this page after this response?
	 *
	 * Free itself never says yes — nothing in Free defers work past the
	 * request. Minification and combining write their file and return its URL
	 * inside the same render; the LCP preload is chosen by parsing the HTML
	 * being sent. It is the question that matters to anything caching in
	 * front of us, so Free asks it on their behalf and lets whoever owns the
	 * deferred work answer.
	 *
	 * Answer TRUE while the work is outstanding for the page being served.
	 * The cost of a false yes is one extra origin hit; the cost of a false no
	 * is an un-optimized page pinned at the edge for the full lifetime, which
	 * is the failure this exists to prevent — so when in doubt, say yes.
	 *
	 * Asked on a `request` only, and that boundary is the whole safety of it.
	 *
	 * A `bake` is generated once, in an admin or CLI request, and serves every
	 * static HIT on the site; a per-page answer frozen into it would be wrong
	 * for every other page.
	 *
	 * A `store` is worse, and cost a live site an afternoon. The pairs written
	 * at store time go into the `.meta` sidecar, which the drop-in replays on
	 * every later HIT — before plugins load, so nothing can re-ask this
	 * question. A hold written there therefore outlives the state that caused
	 * it, and the only thing that clears it is the page being stored again. On
	 * a site where the deferred work never completes, every re-store re-pins
	 * it, and the page is never edge-cacheable again. The symptom is a cache
	 * HIT carrying `no-store` and `X-XSpeed-Edge-Hold: pending` on a page
	 * whose deferred work finished long ago — the sidecar answering with
	 * state nothing can re-ask.
	 *
	 * Holding the MISS is what this is for, and it is enough: that response is
	 * the un-optimized one. The copy we then store is what an edge should
	 * mirror, and when the work does land the module purges the page, which
	 * reaches the edge. The purge is the correctness mechanism; this is only
	 * meant to cover the single render before it.
	 *
	 * @param string $context `request`, `store` or `bake`.
	 */
	public static function edge_optimization_pending( string $context = 'request' ): bool {
		if ( 'request' !== $context ) {
			return false;
		}

		/**
		 * Filter: xspeed_edge_optimization_pending
		 *
		 * @param bool $pending Whether deferred work will still change this page.
		 */
		return (bool) apply_filters( 'xspeed_edge_optimization_pending', false );
	}

	/**
	 * Does mobile cache split this URL into two renders?
	 *
	 * With `mobile_separate` on, Free keys its cache on device and serves a
	 * different page to a phone than to a desktop at the SAME url. No CDN
	 * varies on User-Agent, so an edge holding one of those renders serves it
	 * to everyone: whichever device asked first decides what the other sees,
	 * for the whole lifetime. A wrong page, not a slow one.
	 *
	 * Read from the stored option rather than through Settings_Manager: this
	 * is consulted from the serve path, where the module registry may not
	 * have run.
	 */
	protected static function mobile_cache_splits_html(): bool {
		$stored = self::stored_cache_opts();
		return ! empty( $stored['mobile_separate'] );
	}

	/**
	 * Is this cached page being served for a URL that no purge names?
	 *
	 * Free serves `/post?utm_source=x` from the entry stored for `/post`,
	 * which is what the ignored-params list is for. An edge does not. It
	 * keys on the full URL, so every query string becomes its own copy. A
	 * purge that names `/post` clears one copy and leaves the others for the
	 * whole edge lifetime. A newsletter link can then serve last month's
	 * page. So such a HIT is held, and the edge keeps only URLs a purge can
	 * name. See query_carries_unpurged_param() for which query strings count.
	 *
	 * A HIT only. A MISS is already held as `miss`, and a BYPASS never
	 * reached the cache. And `request` only, because the query string belongs
	 * to the request, not to the entry. One stored file answers `/post` and
	 * every variant of it, so a hold written into its sidecar under `store`
	 * would be replayed by the drop-in for the plain URL as well. A `bake`
	 * says no unless query_variant_edge_headers() is asking for the drop-in.
	 *
	 * @param string $status  `HIT`, `MISS` or `BYPASS`.
	 * @param string $context `request`, `store` or `bake`.
	 */
	private static function serves_query_variant( string $status, string $context ): bool {
		if ( 'HIT' !== $status ) {
			return false;
		}
		if ( 'bake' === $context ) {
			return self::$baking_query_variant;
		}

		return 'request' === $context && self::query_carries_unpurged_param();
	}

	/**
	 * Does this request's query string carry a param that keeps its URL out
	 * of every purge?
	 *
	 * Two kinds do. A param the cache key leaves out, which is anything on
	 * the ignored-params list, judged by query_key_is_ignored() against the
	 * same setting should_cache() reads. And the search and query-form feed
	 * params (`s`, FEED_QUERY_PARAMS). Those have entries keyed their own
	 * way, but they belong to opt-in caches whose URLs no purge names either.
	 *
	 * Any other param that reaches a HIT is part of the page's own address,
	 * which a purge names, so it is not held. A plain-permalink route such
	 * as `/?page_id=2` is the case this leaves alone.
	 */
	private static function query_carries_unpurged_param(): bool {
		$query_raw = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed for its keys only, as should_cache() does; never echoed or stored.
		if ( '' === trim( $query_raw ) ) {
			return false;
		}

		parse_str( $query_raw, $params );
		$cache_opts = Settings_Manager::get( 'cache' );
		$ignored    = is_array( $cache_opts['ignored_query_params'] ?? null ) ? $cache_opts['ignored_query_params'] : array();
		foreach ( array_keys( $params ) as $key ) {
			$key = (string) $key;
			if ( 's' === $key || in_array( $key, self::FEED_QUERY_PARAMS, true ) ) {
				return true;
			}
			if ( self::query_key_is_ignored( $key, $ignored ) ) {
				return true;
			}
		}

		return false;
	}

	/** @see Cache_Ops::query_variant_edge_headers() */
	public static function query_variant_edge_headers(): array {
		return Cache_Ops::query_variant_edge_headers();
	}

	/**
	 * Why, if at all, a cache in front of us should refuse to store this.
	 *
	 * @param string $status        `HIT`, `MISS` or `BYPASS`.
	 * @param string $context       `request`, `store` or `bake`.
	 * @param string $bypass_reason The gate slug, for BYPASS only.
	 * @return string '' or one of bypass|bypass-shape|miss|mobile-split|markdown|cart-vary|pending|query-variant.
	 */
	private static function edge_hold_reason( string $status, string $context, string $bypass_reason ): string {
		$reason = '';

		// The two exempt gates are answered before anything else, or a site
		// with Separate Mobile Cache on would keep holding after the page
		// cache was switched off — which is exactly the "a local toggle must
		// not become a site-wide side effect on infrastructure we do not own"
		// rule below, defeated by the ordering rather than by the logic.
		if ( 'BYPASS' === $status && in_array( $bypass_reason, self::HOLD_EXEMPT_BYPASS, true ) ) {
			/** This filter is documented below. */
			return (string) apply_filters( 'xspeed_edge_hold_reason', '', $status, $context, $bypass_reason );
		}

		// First, because it is the only reason true in every context: the
		// setting is a property of the site, not of one request, so it is the
		// one thing a baked artifact can honestly assert.
		//
		// It is also the only reason that holds a HIT — a response we DID
		// cache — and that is deliberate rather than an artefact of the
		// ordering. With mobile_separate on we key the cache by device and
		// serve different HTML to a phone than to a desktop at the same URL.
		// No CDN varies on User-Agent, so an edge holding one of those
		// renders serves it to everyone and whichever device asked first
		// decides what the other sees. Our copy is fine; theirs would be a
		// wrong page. The static path is switched off in this mode anyway
		// (static_rewrite_allowed()), so these hits come from the drop-in,
		// which carries the same baked answer.
		//
		// Unless the edge keeps a copy per device: then each device's page
		// has its own copy there, and the hold is lifted for the requests
		// that came through it (see edge_lifts_device_hold()).
		if ( self::mobile_cache_splits_html() && ! self::edge_lifts_device_hold( $status, $context ) ) {
			$reason = 'mobile-split';
		} elseif ( 'bake' !== $context && 'BYPASS' !== $status && self::markdown_variant_request() ) {
			// The Markdown entry shares its URL with the HTML page, and edges
			// key on the URL. Holding it keeps an edge from storing Markdown
			// and handing it to browsers. Request and store only: a bake
			// answers for the HTML pages, which this does not touch.
			$reason = 'markdown';
		} elseif ( 'bake' !== $context && 'BYPASS' !== $status && '' !== (string) Cart_Vary::request_suffix() ) {
			// One shopper's copy, with their mini-cart in it. No CDN varies on
			// our cart cookie, so an edge holding it would hand that cart to
			// everyone. Never in `bake`: the drop-in's baked headers serve
			// every visitor, and the copy carries this hold in its .meta.
			// (#649)
			$reason = 'cart-vary';
		} elseif ( 'BYPASS' === $status ) {
			$shaped = in_array( $bypass_reason, array( 'excluded-url', 'query-param' ), true )
				? ! self::path_is_a_personal_exclusion( $bypass_reason )
				: in_array( $bypass_reason, self::REQUEST_SHAPE_BYPASS, true );
			$reason = $shaped ? 'bypass-shape' : 'bypass';
		} elseif ( self::edge_optimization_pending( $context ) ) {
			$reason = 'pending';
		} elseif ( 'MISS' === $status ) {
			$reason = 'miss';
		} elseif ( self::serves_query_variant( $status, $context ) ) {
			// Last, so it only adds a hold where there was none. A variant
			// still waiting for its CSS says `pending`, which is also true,
			// and the CSS modules are still asked on every HIT as before.
			$reason = 'query-variant';
		}

		/**
		 * Filter: xspeed_edge_hold_reason
		 *
		 * Return '' to veto a hold, or a reason string to force one.
		 *
		 * @param string $reason        '' or bypass|bypass-shape|miss|mobile-split|markdown|cart-vary|pending|query-variant.
		 * @param string $status        `HIT`, `MISS` or `BYPASS`.
		 * @param string $context       `request`, `store` or `bake`.
		 * @param string $bypass_reason The gate slug, for BYPASS only.
		 */
		return (string) apply_filters( 'xspeed_edge_hold_reason', $reason, $status, $context, $bypass_reason );
	}

	/**
	 * Was this page excluded because it is personal, or because it is
	 * plumbing we cannot key a cache entry on?
	 *
	 * Answers by removing the structural defaults from the site's own
	 * exclusion list and asking whether anything is left that matches. So a
	 * feed matches only `/feed/` and comes back false; `/my-account/feedback/`
	 * matches `/my-account` and comes back true; and on an "almost pretty"
	 * permalink site, where every path contains `index.php`, an ordinary page
	 * matches nothing else and is correctly treated as public.
	 *
	 * The path only, never the query string — a visitor writes that, and
	 * `/cart/?utm_source=/feed/` must not be able to talk a cart out of its
	 * hold. It is also what `should_cache()` matches the list against.
	 *
	 * Asked for a `query-param` bypass too, because the query gate runs
	 * BEFORE the URL gate, so `/cart/?add-to-cart=12` reports `query-param`
	 * and never reaches `excluded-url` at all. Which gate fired first says
	 * nothing about whose data is on the page.
	 */
	private static function path_is_a_personal_exclusion( string $bypass_reason ): bool {
		$path = self::request_path();
		if ( '' === $path ) {
			return false;
		}

		// Through Settings_Manager, not the raw option, because the schema's
		// default IS the structural list and a fresh install has never
		// written the option. Read raw, every site that has not visited the
		// settings screen looks like a site with no exclusions at all, takes
		// the contradiction branch below, and reports its feeds as personal.
		//
		// Safe here where `mobile_cache_splits_html()` is not: we are only
		// ever called with a bypass reason, and those come from
		// `should_cache()`, which resolved the same settings through
		// `Settings_Manager::get()` to produce them.
		$opts     = Settings_Manager::get( 'cache' );
		$excluded = is_array( $opts['excluded_urls'] ?? null ) ? $opts['excluded_urls'] : array();
		if ( array() === $excluded ) {
			// An `excluded-url` bypass with no exclusion list is a
			// contradiction — something excluded the request and the list
			// cannot say what — so assume personal, because a wasted header
			// costs a little origin traffic while a missing one serves
			// somebody's basket to a stranger. A `query-param` bypass with an
			// empty list is just an ordinary page carrying a parameter, and
			// says nothing about the path at all.
			return 'excluded-url' === $bypass_reason;
		}

		$personal = array_values(
			array_filter(
				$excluded,
				static fn ( $pattern ) => ! in_array( (string) $pattern, self::STRUCTURAL_EXCLUSIONS, true )
			)
		);

		return array() !== $personal && self::exclusions_match_request( $personal );
	}

	/**
	 * The edge/CDN headers to send on a response with this cache status.
	 *
	 * @param string $status        `HIT`, `MISS` or `BYPASS`.
	 * @param string $context       `request` when resolved per request on the
	 *                              PHP serve path, `store` when resolved for
	 *                              one entry's sidecar, `bake` when resolved
	 *                              once and frozen into the drop-in, `rules`
	 *                              when resolved once for the nginx or Apache
	 *                              static block.
	 * @param string $bypass_reason The gate slug, for BYPASS only.
	 * @return array<string,string>
	 */
	public static function edge_headers_for( string $status, string $context = 'request', string $bypass_reason = '' ): array {
		Edge_Hold_Health::begin_policy();
		try {
			// `rules` is a bake in every respect but one: the cache-headers
			// filter is told it is answering for a pasted server rule. Such a
			// rule serves every static HIT for as long as it stays pasted, and
			// nothing regenerates it when the site's expiry or a page's own
			// lifetime (a nonce cap) changes, so a lifetime given there cannot
			// follow the page. The drop-in is rewritten by auto_heal(); a paste
			// is not.
			$filter_context = $context;
			if ( 'rules' === $context ) {
				$context = 'bake';
			}

			$base = array();
			if ( 'HIT' === $status ) {
				/**
				 * Filter: xspeed_edge_cache_headers
				 *
				 * Response headers to add to a cached HTML response. The lifetime
				 * is HIT-only: it is a promise that this copy is worth keeping,
				 * and neither a first render nor a page we refused to cache is
				 * one. The filter is also asked with `MISS` when a first render
				 * is held, and only the `Cache-Tag` from that answer is sent, so
				 * a purge can name a copy an edge stored despite the hold.
				 *
				 * The same filter feeds four regimes and `$context` says which.
				 * On the PHP serve path it runs per request (`request`); at store
				 * time it runs for one entry (`store`); when the drop-in is
				 * generated it runs once (`bake`) and the result answers for
				 * every drop-in HIT on the site; when the nginx or Apache static
				 * block is generated it runs once (`rules`). Anything per-page — a
				 * post id in a cache tag, say — must be skipped under `bake` and
				 * `rules`. A server rule serves every static HIT for as long as it
				 * stays pasted, so a lifetime here can't follow the page: send
				 * none under `rules`.
				 *
				 * @param array<string,string> $headers Header name => value.
				 * @param string               $status  `HIT`, or `MISS` when only the tag of a held first render is wanted.
				 * @param string               $context `request`, `store`, `bake` or `rules`.
				 */
				$base = self::sanitize_edge_headers( (array) apply_filters( 'xspeed_edge_cache_headers', array(), 'HIT', $filter_context ) );
			}

			$reason = self::edge_hold_reason( $status, $context, $bypass_reason );
			if ( '' === $reason ) {
				return $base;
			}
			$detected = Edge_Provider::detect( $context );
			if ( Edge_Provider::is_off( $detected ) ) {
				return $base;
			}
			if ( Edge_Provider::NONE === $detected['confidence']
				&& ! in_array( $reason, self::HOLD_WITHOUT_EVIDENCE, true ) ) {
				return $base;
			}

			$hold = Edge_Provider::hold_headers( $detected['provider'] );

			/**
			 * Filter: xspeed_edge_hold_headers
			 *
			 * The last word on what a hold INSTRUCTS. Runs before sanitising, so
			 * a value that cannot be sent as a header is still dropped, and
			 * before `X-XSpeed-Edge-Hold` is added, so it cannot rewrite the
			 * reason xSpeed held the page for — that is a diagnosis, not an
			 * instruction, and a forged one sends a reader after the wrong
			 * module.
			 *
			 * @param array<string,string> $hold     Header name => value.
			 * @param array<string,string> $detected Provider, confidence, source.
			 * @param string               $reason   Why the hold fired.
			 * @param string               $context  `request`, `store` or `bake`.
			 */
			$hold = (array) apply_filters( 'xspeed_edge_hold_headers', $hold, $detected, $reason, $context );

			// A hold replaces the lifetime rather than sitting beside it: the two
			// describe the same response and would contradict each other. The
			// cache tag survives, because a later purge still has to be able to
			// name whatever the edge picked up on its own terms.
			//
			// On a HIT the tag came with `$base`. A MISS has no `$base`, and that
			// is the case that mattered most: the first render after any purge.
			// An edge whose rule overrides the origin's lifetime stores it
			// despite the hold, and with no tag on it the next tag purge cannot
			// reach it, so an edit stayed stale for the edge's whole lifetime
			// (QA, 2026-09-23). So a held MISS asks the same filter for its tag
			// and keeps the tag alone; the lifetime in the answer is dropped,
			// because the hold is the instruction for this response.
			$tag = $base['Cache-Tag'] ?? '';
			if ( '' === $tag && 'MISS' === $status ) {
				$tagged = self::sanitize_edge_headers( (array) apply_filters( 'xspeed_edge_cache_headers', array(), 'MISS', $filter_context ) );
				$tag    = $tagged['Cache-Tag'] ?? '';
			}
			if ( '' !== $tag ) {
				$hold['Cache-Tag'] = $tag;
			}

			// Never argue with a stronger answer WordPress already gave. It sends
			// `no-store, private` of its own accord on a logged-in, 404 or
			// password-protected response, from WP::send_headers() — which runs
			// before template_redirect, so it is already on the wire by the time
			// we get here. Ours is the weaker statement of the two; replacing it
			// would be a downgrade dressed as a fix. Only meaningful per request:
			// a bake has no response to inspect.
			if ( 'request' === $context && isset( $hold['Cache-Control'] ) && self::cache_control_already_stronger() ) {
				unset( $hold['Cache-Control'] );
			}

			// A page we refused to cache must not carry a validator either. A
			// `Last-Modified` left on it invites a conditional request, and a
			// shared cache that gets a 304 back serves the copy it should not
			// have stored. Only on a bypass, and only per request: a MISS is
			// about to be stored by us, so its validator is ours to keep.
			if ( 'request' === $context && 'bypass' === $reason && ! headers_sent() ) {
				header_remove( 'Last-Modified' );
			}

			$hold = self::sanitize_edge_headers( $hold );

			// Name the reason in the hold set itself, rather than sending it
			// separately from mark().
			//
			// "Why is my page not being cached at the edge?" is the question this
			// answers, and mark() could only answer it on the PHP serve path. The
			// other emitters send whatever this function returns and never ran
			// mark() at all — so the responses hardest to explain went out
			// carrying `no-store` with nothing beside it to say why. Chiefly the
			// drop-in, which serves from the `.meta` sidecar written under
			// `store` and from the literal baked under `bake`, before plugins
			// load and with no way to re-ask (the symptom
			// edge_optimization_pending() describes above).
			//
			// The nginx and Apache blocks are a third path in principle and
			// almost never in practice: they are only installed when
			// static_rewrite_allowed() is true, and the one reason a stock site
			// can hold in their bake is `mobile-split`, which is exactly what
			// makes that false. `query-variant` is baked for the drop-in alone,
			// since both blocks refuse a query string. They will carry a hold
			// where a site forces one through `xspeed_edge_hold_reason`, and
			// otherwise have none to carry.
			//
			// Added AFTER sanitising and banned in NEVER_AN_EDGE_HEADER, so
			// neither of the two filters above can forge a reason or suppress the
			// real one.
			//
			// Reduced to the slug CHARACTER CLASS, not checked against the six
			// slugs: `xspeed_edge_hold_reason` is documented as able to force a
			// reason, and a site that forces its own deserves to see it. What is
			// not negotiable is the shape, because this value reaches an
			// .htaccess and an nginx conf as well as a response header — so no
			// CR/LF, no `$`, no `%`, no `\`, and a length a config file can hold.
			$slug = preg_replace( '/[^a-z0-9-]/', '', strtolower( $reason ) );
			if ( is_string( $slug ) && '' !== $slug ) {
				$hold['X-XSpeed-Edge-Hold'] = substr( $slug, 0, 32 );
			}

			Edge_Hold_Health::resolved_hold( $detected, $reason, $context );
			return $hold;
		} finally {
			Edge_Hold_Health::end_policy();
		}
	}

	/** Has something already sent a Cache-Control at least as strict as ours? */
	private static function cache_control_already_stronger(): bool {
		$lines = headers_list();
		foreach ( $lines as $line ) {
			if ( 0 !== stripos( $line, 'cache-control:' ) ) {
				continue;
			}
			if ( preg_match( '/\b(?:no-store|private)\b/i', $line ) ) {
				Edge_Hold_Health::preserve_cache_control( $lines );
				return true;
			}
		}

		return false;
	}

	/**
	 * Edge headers that belong to THIS page rather than to every page.
	 *
	 * `edge_headers_for('HIT','bake')` is the answer frozen into the drop-in
	 * and the server rules: one set, serving the whole site. But the answer
	 * for one URL can legitimately differ — a page whose deferred work is
	 * still outstanding, say — and that answer has nowhere to live, because
	 * the baked set is all the fast paths know about.
	 *
	 * So ask again in a `store` context, with the request still in scope, and
	 * return the pairs only when they differ from the baked ones. Identical is
	 * the overwhelmingly common case and writes nothing: pages do not pay a
	 * sidecar for an answer the drop-in already has.
	 *
	 * Memoised because two callers ask within one store — the sidecar writer
	 * and the static-tree guard — and the filters behind it are not required
	 * to be cheap.
	 *
	 * A page with a lifetime of its own also gets its own pairs, whenever
	 * they grant an edge any lifetime at all. The lifetime is cut to the
	 * page's (see cap_edge_lifetime()), and the pairs are returned even when
	 * the cut leaves them equal to the baked ones. Returning them keeps the
	 * page off the static tree, and it has to: only the two PHP paths can
	 * count a lifetime down as the copy ages. The web server sends the baked
	 * value from whatever age the file has reached, so a page capped to its
	 * nonce would reach the edge with hours of dead nonce still to serve.
	 *
	 * write_meta() resolves that lifetime and passes it on the first call.
	 * The static-tree guards ask afterwards and read the memo. Both store
	 * paths call write_meta() before their guard.
	 *
	 * @param int|null $own_ttl The entry's own lifetime in seconds, when it
	 *                          differs from the site's (the sidecar `ttl`).
	 * @return array<string,string> Empty when this page needs no override.
	 */
	private static function per_entry_edge_headers( ?int $own_ttl = null ): array {
		if ( is_array( self::$per_entry_edge ) ) {
			return self::$per_entry_edge;
		}
		$baked   = self::edge_headers_for( 'HIT', 'bake' );
		$request = self::edge_headers_for( 'HIT', 'store' );
		if ( null !== $own_ttl && self::grants_edge_lifetime( $request ) ) {
			self::$per_entry_edge = self::cap_edge_lifetime( $request, $own_ttl );
			return self::$per_entry_edge;
		}
		self::$per_entry_edge = ( $request === $baked ) ? array() : $request;

		return self::$per_entry_edge;
	}

	/**
	 * Cut every lifetime an edge header grants down to `$seconds`.
	 *
	 * The lifetime in a HIT's pairs comes from `xspeed_edge_cache_headers`
	 * and describes the site, so it says nothing of a page whose own lifetime
	 * is shorter: one carrying a nonce (#236), one with a per-post expiry,
	 * one a `xspeed_cache_max_age` filter shortened. xSpeed rebuilds that page
	 * on time, and an edge holding it for the site's lifetime goes on serving
	 * the old copy anyway. Nothing tells the edge when our copy expires,
	 * because an expiry is not a purge. For a nonce page that is a broken
	 * form for every visitor until the next purge.
	 *
	 * Only shortens. A `max-age` or `s-maxage` already under `$seconds` is
	 * kept, so a hold's `s-maxage=0` stays 0. Only headers named `*-Control`
	 * are touched; a `Cache-Tag` that happens to contain the text is not a
	 * directive.
	 *
	 * @param array<string,string> $headers Header name => value.
	 * @param int                  $seconds The most any of them may grant.
	 * @return array<string,string>
	 */
	public static function cap_edge_lifetime( array $headers, int $seconds ): array {
		$seconds = max( 0, $seconds );
		foreach ( $headers as $name => $value ) {
			if ( ! preg_match( self::EDGE_LIFETIME_HEADER, (string) $name ) ) {
				continue;
			}
			$capped = preg_replace_callback(
				self::EDGE_LIFETIME_DIRECTIVE,
				static function ( array $m ) use ( $seconds ): string {
					return $m[1] . '=' . min( (int) $m[2], $seconds );
				},
				(string) $value
			);
			if ( is_string( $capped ) ) {
				$headers[ $name ] = $capped;
			}
		}

		return $headers;
	}

	/**
	 * Does any `*-Control` header in the set let an edge keep the response?
	 *
	 * @param array<string,string> $headers Header name => value.
	 */
	private static function grants_edge_lifetime( array $headers ): bool {
		foreach ( $headers as $name => $value ) {
			if ( ! preg_match( self::EDGE_LIFETIME_HEADER, (string) $name ) ) {
				continue;
			}
			if ( preg_match_all( self::EDGE_LIFETIME_DIRECTIVE, (string) $value, $m ) ) {
				foreach ( $m[2] as $seconds ) {
					if ( (int) $seconds > 0 ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Seconds a cached entry has left, when it has a lifetime of its own.
	 *
	 * Read from the sidecar `ttl`, which write_meta() records only when the
	 * entry's lifetime differs from the site's. That is the drop-in's rule
	 * too, so both PHP serve paths count down the same entries. Null for an
	 * entry that follows the site's lifetime: what the edge is told about
	 * those is the site's lifetime, unchanged.
	 *
	 * @param array<string,mixed> $meta The entry's sidecar, from read_meta().
	 * @param string              $file The cached file being served.
	 */
	private static function entry_lifetime_left( array $meta, string $file ): ?int {
		$ttl = isset( $meta['ttl'] ) ? (int) $meta['ttl'] : 0;
		if ( $ttl < 1 ) {
			return null;
		}
		$mtime = file_exists( $file ) ? filemtime( $file ) : false;
		if ( false === $mtime ) {
			return null;
		}

		return max( 0, $ttl - ( time() - (int) $mtime ) );
	}

	/** @see Cache_Ops::edge_headers_literal() */
	protected static function edge_headers_literal( array $headers ): string {
		return Cache_Ops::edge_headers_literal( $headers );
	}

	/** @see Cache_Ops::quote_directive_value() */
	protected static function quote_directive_value( string $value ): string {
		return Cache_Ops::quote_directive_value( $value );
	}

	/** @see Cache_Ops::static_hit_directives() */
	protected static function static_hit_directives( string $directive ): array {
		return Cache_Ops::static_hit_directives( $directive );
	}

	/**
	 * Keep only pairs that can be sent as a header verbatim.
	 *
	 * These values reach three different emitters — PHP's header(), an nginx
	 * `add_header` and an Apache `Header always set` — so a name with a space
	 * or a value carrying CR/LF is not merely malformed, it is a
	 * response-splitting vector in the first and a broken server config in
	 * the other two. Names must be token-shaped; values lose CR/LF and are
	 * dropped if nothing survives.
	 *
	 * @param array<mixed,mixed> $headers Raw pairs.
	 * @return array<string,string>
	 */
	public static function sanitize_edge_headers( array $headers ): array {
		$clean = array();
		foreach ( $headers as $name => $value ) {
			// Never let one of these through, whoever asked. They describe the
			// transfer rather than the caching policy, and getting one wrong
			// from a settings field is a white screen: `Content-Encoding: gzip`
			// on an uncompressed body, a `Content-Length` that disagrees with
			// the bytes. `X-XSpeed-Cache` is ours and a second copy would lie
			// to whoever reads it.
			if ( is_string( $name ) && in_array( strtolower( $name ), self::NEVER_AN_EDGE_HEADER, true ) ) {
				continue;
			}
			// `\z`, not `$`: PCRE's `$` also matches immediately BEFORE a
			// trailing newline, so "Cache-Tag\n" passes a `$` check and gets
			// concatenated raw into the generated .htaccess — splitting one
			// Header directive across two lines, which is a syntax error
			// Apache reports as a 500 on every request while `httpd -t` stays
			// green (.htaccess is parsed per request, not at load).
			if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9-]+\z/', $name ) ) {
				continue;
			}
			if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
				continue;
			}
			$value = trim( str_replace( array( "\r", "\n" ), '', (string) $value ) );
			if ( '' === $value ) {
				continue;
			}
			// `$` is a variable reference in an nginx string and `%` is a
			// format tag to Apache's mod_headers, which rejects an
			// unrecognised one — in .htaccess that is a 500 on every request
			// while `httpd -t` still reports OK, because .htaccess is parsed
			// per request. `\` escapes the quote in the PHP literal baked into
			// the drop-in. None of them can be escaped reliably in all three
			// places at once, and nothing a cache reads needs any of them, so
			// the value is dropped rather than mangled.
			if ( preg_match( '/[$%\\\\]/', $value ) ) {
				continue;
			}
			$clean[ $name ] = $value;
		}

		return $clean;
	}

	/**
	 * Bypass gates that describe THE VISITOR rather than THIS REQUEST.
	 *
	 * Only these may be recorded in the bypass cookie. A visitor-scoped
	 * verdict stays true for the visitor's next request — they are still
	 * logged in, still hold a cart cookie — so the web server can act on
	 * it without booting PHP.
	 *
	 * Every other gate describes the request in front of us: its method,
	 * its URL, its query string, the client's user agent. Persisting one
	 * of those pins a visitor to the uncached path over a property that
	 * was never theirs to begin with. (#218)
	 */
	private const VISITOR_SCOPED_BYPASS = array( 'logged-in', 'excluded-cookie' );

	/**
	 * Whether $reason describes the visitor (persist it) or merely this
	 * request (don't).
	 *
	 * Split out as a pure function because it is the whole decision behind
	 * the bypass cookie, and the cookie write itself (setcookie()) can't be
	 * asserted in a unit test.
	 */
	public static function bypass_is_visitor_scoped( string $reason ): bool {
		return in_array( $reason, self::VISITOR_SCOPED_BYPASS, true );
	}

	/** Option holding the home page's last cache verdict, for `/signals`. */
	public const HOME_VERDICT_OPTION = 'xspeed_home_cache_verdict';

	/**
	 * Bypass gates that say nothing about whether the home page is cached
	 * for an ordinary visitor.
	 *
	 * The visitor gates (a login, a cart cookie) and the request-shape gates
	 * (a POST, a query string, a bot's user agent) are true for one request
	 * and false for the next. Recording them would make the verdict flip on
	 * every visit to a busy store's home page, and each flip is a database
	 * write. What is left describes the site: the cache is off, the home
	 * page is excluded, or something refuses it on every request.
	 */
	private const HOME_VERDICT_SKIP = array( 'logged-in', 'excluded-cookie', 'no-cache-cookie', 'non-get', 'query-param', 'user-agent', 'non-frontend' );

	/** At most one write of the home verdict per this many seconds. */
	private const HOME_VERDICT_MIN_GAP = 60;

	/**
	 * Remember whether the home page was cached, and if not, why.
	 *
	 * The bypass reason only leaves the site as `X-XSpeed-Reason` under
	 * WP_DEBUG (#10), so support and the speed scanner could not tell "page
	 * cache off" from any other bypass (#598). This keeps the last verdict
	 * for `/signals`. It writes only when the verdict changes, and a change
	 * to a bypass not more than once a minute, so a home page served by PHP
	 * on every request does not add a write per visitor.
	 *
	 * A change to "cacheable" is always written. Once it is, the next
	 * visitors get the cached copy and never reach PHP, so a write held back
	 * here would never come: turning the cache on within a minute of a
	 * "cache off" verdict left `/signals` saying "off" until the cached home
	 * page expired (QA on #626). It cannot flap either, since every second
	 * write is a bypass, and those still wait a minute.
	 *
	 * @param string $reason The bypass slug, or '' when the page is cacheable.
	 */
	private static function note_home_verdict( string $reason ): void {
		if ( in_array( $reason, self::HOME_VERDICT_SKIP, true ) || ! self::request_is_home() ) {
			return;
		}

		$now  = time();
		$last = get_option( self::HOME_VERDICT_OPTION );
		if ( is_array( $last ) && isset( $last['bypass'] ) ) {
			if ( $last['bypass'] === $reason ) {
				return;
			}
			if ( '' !== $reason && $now - (int) ( $last['since'] ?? 0 ) < self::HOME_VERDICT_MIN_GAP ) {
				return;
			}
		}

		// Autoloaded: it is a few bytes, and an autoloaded read costs nothing
		// on the request that compares against it.
		update_option(
			self::HOME_VERDICT_OPTION,
			array(
				'bypass' => $reason,
				'since'  => $now,
			),
			true
		);
	}

	/**
	 * Whether this request is for the home page itself.
	 *
	 * Compares paths rather than asking is_front_page(): the buffer hook is
	 * filterable (`xspeed_cache_buffer_hook`) and may run before the main
	 * query exists.
	 */
	private static function request_is_home(): bool {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared, never stored or echoed.
		$path = (string) strtok( $uri, '?' );
		$home = (string) ( function_exists( 'wp_parse_url' ) ? wp_parse_url( home_url( '/' ), PHP_URL_PATH ) : parse_url( home_url( '/' ), PHP_URL_PATH ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback for early-boot contexts only.

		return '' !== $path && rtrim( $path, '/' ) === rtrim( $home, '/' );
	}

	/** @see Cache_Ops::home_verdict() */
	public static function home_verdict(): ?array {
		return Cache_Ops::home_verdict();
	}

	public function maybe_start_cache() {
		// The site's one 404 entry must not answer before the plugins that
		// serve a virtual file have had their turn. They answer on this same
		// hook at the default priority (ThinkRank's llms.txt, for one) and
		// exit, while this runs at priority 0, so the cached 404 page went
		// out for a URL that had a file. Look again last on the hook: a
		// request still here then is a real 404. (#744)
		if ( self::should_cache_404() && function_exists( 'current_action' ) ) {
			$hook = (string) current_action();
			if ( '' !== $hook && ! self::$deferred_404 ) {
				self::$deferred_404 = true;
				add_action( $hook, array( $this, 'maybe_start_cache' ), PHP_INT_MAX );
				return;
			}
		}

		$cacheable = self::should_cache();
		self::note_home_verdict( $cacheable ? '' : self::bypass_reason() );

		if ( ! $cacheable ) {
			// PHP has just evaluated the FULL exclusion rule list — including
			// the `~regex` patterns the server config can't express — and
			// decided this response must not be served from cache. Record that
			// verdict in the conventional bypass cookie so the web server can
			// enforce it on subsequent requests without starting PHP.
			//
			// This is what stops most settings changes from needing an nginx
			// reload: the config tests one fixed cookie name forever, and the
			// rule list behind it can change freely.
			//
			// But ONLY when the verdict is about the visitor. A request-shape
			// gate — `non-get` above all — says nothing about who is asking,
			// and persisting it pinned that visitor to the uncached path for
			// the rest of their session: one search-form POST, one comment,
			// one `curl -I` from an uptime monitor, and every later GET
			// bypassed. It could not self-heal either, because the bypass
			// cookie is itself in excluded_cookies, so the next GET bypassed
			// with `excluded-cookie` and landed right back here, where
			// sync_bypass_cookie()'s no-change short-circuit left the cookie
			// exactly where it was. (#218)
			if ( self::bypass_is_visitor_scoped( self::bypass_reason() ) ) {
				self::sync_bypass_cookie( true );
			}
			self::stop_capture();
			return;
		}

		// Cacheable: clear any stale bypass cookie, or a visitor who once
		// had a cart would keep skipping the fast path long after checkout.
		self::sync_bypass_cookie( false );

		// The Markdown entry answers the same URL as the HTML page; tell any
		// cache downstream that the answer depends on Accept.
		if ( self::markdown_variant_request() && ! headers_sent() ) {
			header( 'Vary: Accept', false );
		}

		$key  = self::cache_key();
		$file = self::cache_file_for( $key );

		if ( file_exists( $file ) && ! self::is_expired( $file ) && self::serve_hit( $key, $file ) ) {
			exit;
		}

		// Cache miss → render fresh + write cache. On LiteSpeed we send an
		// explicit "stand down" header so the server's LSCache module does
		// NOT cache + shadow our response — xSpeed's own .htaccess static
		// rewrite owns hit serving (and hit accounting) here, exactly as on
		// Apache. See maybe_emit_lscache_headers() for the full rationale.
		self::maybe_emit_lscache_headers();

		// We're about to render fresh + cache → miss for this request.
		// …UNLESS this request is a 404 or a known bot/scanner. Those reach the
		// render path too, but counting them as cache misses makes the ratio
		// meaningless — a wave of `/wp-x7.php` scanner 404s reads as a collapsing
		// cache when nothing is wrong. Runs at template_redirect (priority 0), so
		// is_404() is already resolved. Excluded requests are tallied separately
		// for the "you absorbed N scanner hits" line, not dropped. (#118)
		if ( self::miss_is_excluded() ) {
			Hit_Counter::record_excluded();
		} else {
			Hit_Counter::record_miss();
		}

		// Stamp it, so "eligible but not cached yet" is visibly different
		// from "deliberately bypassed" (issue #10). Headers can't be sent
		// after the body starts, so this has to happen here, not in
		// finalize_buffer() — nothing has been output at template_redirect.
		self::mark( 'MISS' );


		// WP < 6.9 fallback: ob_start() with a callback, paired with an
		// explicit shutdown close so the buffer lifecycle is visible to
		// reviewers and Plugin Check, instead of relying on PHP's implicit
		// request-end flush. We record our nesting level so close_buffer()
		// flushes ONLY the buffer we opened.
		self::$asset_stamp_at_open = class_exists( '\\XSpeed\\Minifier' ) ? Minifier::purge_stamp() : null;

		self::decide_deferred_write();
		ob_start( array( __CLASS__, 'finalize_buffer' ) );
		self::$buffer_level = ob_get_level();

		add_action( 'shutdown', array( __CLASS__, 'close_buffer' ), 0 );
	}

	/**
	 * Serve a stored entry as a HIT on the PHP serve path.
	 *
	 * The entry is opened before anything that can run add-on code. mark()
	 * resolves the edge filters, and a listener on
	 * `xspeed_edge_optimization_pending` may purge this very page. The file
	 * used to be read only after mark(), so a purge in that window sent a
	 * `HIT (php)` with an empty body. An open handle still reads after the
	 * file is unlinked. An entry that cannot be opened, or holds no bytes,
	 * sends nothing, and the caller renders the page as a MISS. (#887)
	 *
	 * @param string $key  Cache key of the entry.
	 * @param string $file Absolute path to its .html file.
	 * @return bool True when a response was sent and the caller should exit.
	 */
	private static function serve_hit( string $key, string $file ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- streaming our own cache file; WP_Filesystem would buffer it through memory. A concurrent purge makes this fail, which is handled below.
		$handle = @fopen( $file, 'rb' );
		if ( false === $handle ) {
			return false;
		}
		$stat = fstat( $handle );
		if ( false === $stat || $stat['size'] <= 0 ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- our own handle.
			return false;
		}

		// Symmetric with the miss branch below: a bot, scanner or one of
		// xSpeed's own warm/benchmark requests that lands a HIT must not
		// inflate the ratio either — excluding only their misses would
		// shrink the denominator while their hits kept feeding the
		// numerator, making the displayed ratio MORE optimistic than
		// before the exclusion existed.
		if ( self::miss_is_excluded() ) {
			Hit_Counter::record_excluded();
		} else {
			Hit_Counter::record_hit();
		}
		// Emit the HIT marker on THIS path too. The drop-in
		// (advanced-cache.php) sends "HIT (php)" and the nginx static
		// rewrite sends "HIT (nginx)", but this template_redirect
		// serve path — the one that runs when the drop-in isn't loaded
		// (e.g. WP_CACHE not true) — previously streamed the cached
		// file with NO marker, so a genuine HIT looked like a MISS in
		// the response headers. Same header + value as the drop-in.
		//
		// The sidecar is read first because the HIT's edge lifetime
		// depends on it: an entry with a lifetime of its own may not be
		// kept at the edge past it. See entry_lifetime_left().
		$meta = self::read_meta( $key );
		self::mark( 'HIT (php)', '', self::entry_lifetime_left( $meta, $file ) );
		// Replay stored response bits so the HIT matches the original:
		// a non-HTML Content-Type (cached feeds, sitemaps) and a non-200
		// status (a cached 404 must serve 404, not 200). No-op for
		// ordinary pages, which write no .meta.
		if ( ! headers_sent() ) {
			if ( ! empty( $meta['status'] ) ) {
				self::send_status( (int) $meta['status'] );
			}
			if ( ! empty( $meta['content_type'] ) && is_string( $meta['content_type'] ) ) {
				header( 'Content-Type: ' . $meta['content_type'] );
			}
			// Conditional GET: emit Last-Modified + ETag and answer a
			// matching If-Modified-Since / If-None-Match with 304 so
			// aggregators (and browsers) skip re-downloading an unchanged
			// cached response — the bandwidth win feeds are about.
			// (FBS-82407 #5)
			if ( self::serve_not_modified( $file, (int) $stat['mtime'] ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- our own handle.
				return true; // 304 sent, no body.
			}
		}
		// Serve the precompressed Brotli sibling when the client accepts
		// it (an add-on, the Pro Brotli module, wrote <file>.br). On this
		// PHP serve path the web server never sees the .br, so without
		// this a br-capable client got the plain .html — precompression
		// did nothing here. Falls through to the plain .html otherwise.
		$br = self::maybe_serve_brotli( $file );
		if ( null !== $br ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- streaming our own cache file; a purge may have removed it, which falls back to the open .html.
			$br_handle = @fopen( $br, 'rb' );
			if ( false !== $br_handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- our own handle.
				$handle = $br_handle;
			} else {
				header_remove( 'Content-Encoding' );
			}
		}
		self::send_open_file( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- our own handle.
		return true;
	}

	/**
	 * Send the rest of an open file to the client.
	 *
	 * Not fpassthru(): hosts disable it, and calling a disabled function is a
	 * fatal error, so every PHP-path HIT went out as a 500 (#928). Not
	 * readfile( $path ) either: the entry may have been purged since it was
	 * opened, and only the handle still reads it (#887).
	 *
	 * @param resource $handle Open, readable handle.
	 */
	private static function send_open_file( $handle ): void {
		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streaming our own open cache file.
			if ( false === $chunk || '' === $chunk ) {
				return;
			}
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a stored cache entry, sent byte for byte.
		}
	}

	/**
	 * Close the cache buffer opened by maybe_start_cache().
	 *
	 * Guarded by the recorded buffer level so we never flush a buffer that
	 * another plugin pushed on top of (or under) ours. If something else is
	 * currently on top, we leave the stack alone — PHP's shutdown sequence
	 * will unwind buffers in order and our finalize_buffer() callback will
	 * still run when our level becomes the topmost one.
	 */
	public static function close_buffer() {
		if ( null === self::$buffer_level ) {
			return;
		}
		if ( ob_get_level() === self::$buffer_level ) {
			ob_end_flush();
		}
		self::$buffer_level = null;
	}

	/**
	 * Are we buffering this request?
	 *
	 * Asked by Css_Combine_Buffer, which needs the finished HTML but must not
	 * open a second buffer when this one is already going to hand it the page
	 * through `xspeed_cache_final_html`. False here means the request is not
	 * cacheable — cache off, excluded URL, logged in — and the combiner has to
	 * provide its own buffer or it silently stops working. (#195)
	 */
	public static function is_buffering(): bool {
		return null !== self::$buffer_level;
	}

	/**
	 * Is a render-time translation plugin going to wrap our output buffer?
	 *
	 * TranslatePress opens its translation buffer on `init` priority 0. We
	 * open ours on `template_redirect`, which runs much later, so ours nests
	 * INSIDE theirs. PHP unwinds output buffers LIFO — innermost callback
	 * first — so `finalize_buffer()` saw the raw, pre-translation HTML and
	 * cached that, while the live visitor still got the translated bytes from
	 * TRP's outer buffer.
	 *
	 * Result: the first (MISS) visitor to /fr/some-page/ got correct French;
	 * every visitor after got English body text under a `lang="fr-FR"`
	 * document, plus TRP's internal `#TRPLINKPROCESSED` link markers, which
	 * TRP strips at the very end of its own buffer and which therefore leak
	 * into anything captured from inside it.
	 *
	 * Note the ordering cannot be fixed from TRP's side: its
	 * `trp_start_output_buffer_priority` filter only moves the PRIORITY on
	 * `init`, and `init` always fires before `template_redirect` whatever the
	 * priority. The buffer that has to move is ours.
	 *
	 * Detected by main class rather than plugin path, so a renamed directory
	 * or a bundled copy still matches.
	 */
	public static function translation_plugin_active(): bool {
		$active = class_exists( 'TRP_Translate_Press' );

		/**
		 * Whether to treat this request as wrapped by a translation buffer.
		 *
		 * Lets a site add another render-time translation plugin (or opt out)
		 * without patching the engine.
		 *
		 * @param bool $active
		 */
		return (bool) apply_filters( 'xspeed_translation_plugin_active', $active );
	}

	/**
	 * Open the outer capture buffer, on `init` priority -100.
	 *
	 * TranslatePress is not the only plugin that rewrites the page from a
	 * buffer opened before ours. ShortPixel's WebP "Global" delivery opens
	 * one on `init` too, and a CDN or image plugin can do the same. Each of
	 * them wraps the cache buffer, so the MISS visitor got their changes and
	 * the stored copy did not. This buffer sits outside them and only copies
	 * bytes. maybe_start_cache() decides whether the copy is needed and
	 * stops it otherwise, so an ordinary request keeps the immediate write.
	 *
	 * A buffer opened before `init` priority -100 (an mu-plugin, `php.ini`
	 * output_buffering) is still outside this one. (#768)
	 */
	public static function open_outer_capture(): void {
		if ( null !== self::$outer_capture_level ) {
			return;
		}
		if ( ! self::translation_plugin_active() && ! self::outer_capture_enabled() ) {
			return;
		}
		// `init` fires on EVERY request type, and translation_plugin_active()
		// is a class_exists() check that is true site-wide. Without this
		// guard the buffer opened on REST, admin-ajax, cron and WP-CLI too.
		// None of those reach template_redirect, so the collected bytes were
		// never released: a long-running WP-CLI command copied every byte of
		// its output into a string that grew for the life of the process.
		if ( is_admin()
			|| wp_doing_ajax()
			|| wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return;
		}
		// should_cache() refuses all of these, so a copy would never be used.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'GET' !== $method || is_user_logged_in() ) {
			return;
		}
		$opts = Settings::get();
		if ( empty( $opts['cache_enabled'] ) ) {
			return;
		}

		self::$translated_output = '';
		self::$capture_stopped   = false;
		self::$capture_cleaned   = false;
		ob_start( array( __CLASS__, 'capture_outer_buffer' ) );
		self::$outer_capture_level = ob_get_level();
	}

	/**
	 * Output-buffer callback of the capture buffer. It never changes the
	 * response.
	 *
	 * @param string $chunk Bytes since the last flush.
	 * @param int    $phase PHP_OUTPUT_HANDLER_* flags.
	 * @return string The same bytes.
	 */
	public static function capture_outer_buffer( $chunk, $phase = PHP_OUTPUT_HANDLER_FINAL ) {
		// ob_clean() or ob_end_clean() threw these bytes away, so the
		// visitor never got them and our copy no longer matches the page.
		if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
			self::$capture_cleaned   = true;
			self::$translated_output = '';
			return $chunk;
		}
		if ( ! self::$capture_stopped && ! self::$capture_cleaned ) {
			self::$translated_output .= (string) $chunk;
		}
		return $chunk;
	}

	/**
	 * Decide, just before the cache buffer opens, whether its write has to
	 * wait for the buffers around it.
	 *
	 * Every buffer opened since the capture buffer wraps the cache buffer,
	 * and its callback runs after finalize_buffer(). (#768)
	 */
	private static function decide_deferred_write(): void {
		self::$defer_write = null !== self::$outer_capture_level
			&& self::foreign_buffer_between( ob_list_handlers(), self::$outer_capture_level );
		if ( ! self::$defer_write && ! self::translation_plugin_active() ) {
			self::stop_capture();
		}
	}

	/** Stop keeping a copy of the page, and release what was kept. */
	private static function stop_capture(): void {
		self::$capture_stopped   = true;
		self::$translated_output = '';
	}

	/**
	 * May the outer capture buffer open on frontend requests?
	 */
	public static function outer_capture_enabled(): bool {
		/**
		 * Whether to open the outer capture buffer, so the cache stores the
		 * page after other plugins' output buffers have changed it.
		 *
		 * Return false to keep the cache buffer as the only one, as before
		 * #768. A translation plugin detected by
		 * `xspeed_translation_plugin_active` still opens it.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'xspeed_outer_buffer_capture', true );
	}

	/**
	 * Is another plugin's buffer open between the capture buffer and the
	 * cache buffer about to open?
	 *
	 * Pure, so the decision is testable without a real buffer stack.
	 * A buffer without a callback passes bytes through unchanged. A
	 * compression handler changes the encoding, not the HTML, and the copy
	 * it would hand us is gzip, not a page; the immediate write is right
	 * for both.
	 *
	 * @param string[] $handlers      ob_list_handlers(), outermost first.
	 * @param int      $capture_level Level the capture buffer opened at.
	 */
	public static function foreign_buffer_between( array $handlers, int $capture_level ): bool {
		if ( $capture_level < 1 || count( $handlers ) <= $capture_level ) {
			return false;
		}
		// Something closed the capture buffer and another took its level.
		if ( __CLASS__ . '::capture_outer_buffer' !== ( $handlers[ $capture_level - 1 ] ?? '' ) ) {
			return false;
		}
		$passthrough = array( 'default output handler', 'ob_gzhandler', 'zlib output compression' );
		foreach ( array_slice( $handlers, $capture_level ) as $handler ) {
			if ( ! in_array( $handler, $passthrough, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Write the cache file for a request whose output was wrapped by a
	 * render-time translation plugin, or by another plugin's buffer opened
	 * between the capture buffer and ours (#768).
	 *
	 * Registered as a PHP shutdown function (not a WP `shutdown` action) so
	 * it runs after PHP has unwound the output-buffer stack — by which point
	 * the translation plugin's callback has transformed the bytes and its
	 * internal markers are gone.
	 *
	 * finalize_buffer() has already applied the status gate, the
	 * xspeed_cache_final_html filter and HTML minification to its own copy
	 * and then declined to write it. Here we re-run only what's needed on
	 * the bytes the outer buffers produced: minify and sign (and the filter
	 * when a mid-render flush kept it off the sent bytes), write, and fire
	 * the same downstream hooks so Brotli / static-tree listeners behave
	 * identically to the ordinary path.
	 */
	public static function write_deferred_translated_cache(): void {
		$key                = self::$deferred_key;
		self::$deferred_key = null;

		// Release the collected bytes BEFORE the early return, so the static
		// is cleared on every path rather than only when a key survived.
		$full                    = self::$translated_output;
		self::$translated_output = '';

		$completed              = self::$render_completed;
		self::$render_completed = false;

		$asset_stamp                = self::$deferred_asset_stamp;
		self::$deferred_asset_stamp = null;

		$finished                     = self::$deferred_sent_finished;
		self::$deferred_sent_finished = false;

		$cleaned               = self::$capture_cleaned;
		self::$capture_cleaned = false;
		self::$capture_stopped = false;

		if ( null === $key ) {
			return;
		}

		// ob_clean() or ob_end_clean() discarded part of what we collected,
		// so it is not the page the visitor got.
		if ( $cleaned ) {
			return;
		}

		// Did the render actually finish?
		//
		// This runs as a PHP shutdown function, which fires after a wp_die()
		// or a bare exit() just as readily as after a clean render — but in
		// those cases finalize_buffer() never returned, so the bytes we hold
		// are a page that was cut off partway through. The length and
		// TRPLINKPROCESSED checks below don't catch that: a fatal after the
		// footer's translated markup is both over 255 bytes and free of TRP
		// markers, i.e. truncated but entirely plausible. Caching it would
		// freeze a half-rendered page under the real key for the full TTL.
		//
		// Serving this one URL uncached is the cheap failure; the corrupt
		// cache entry is the expensive one.
		if ( ! $completed ) {
			return;
		}

		if ( strlen( $full ) < 255 ) {
			return;
		}

		// Refuse to cache a copy still carrying the translation plugin's
		// internal link markers. TRP strips these at the very end of its own
		// buffer, so their presence means we captured too early — and a
		// cached page containing them is SEO-visible damage. Better to serve
		// this URL uncached than to freeze broken markup for the full TTL.
		if ( false !== strpos( $full, 'TRPLINKPROCESSED' ) ) {
			return;
		}

		// A compression handler between the buffers hands us gzip, not a
		// page. Stored as .html it would be served as garbage on every HIT.
		if ( "\x1f\x8b" === substr( $full, 0, 2 ) ) {
			return;
		}

		// After a mid-render flush, finalize_buffer() could only change the
		// stored copy, not the bytes sent, so the final-HTML transforms never
		// reached what we collected. Run them here. (#768)
		if ( ! $finished ) {
			$collected = $full;
			/** This filter is documented in includes/class-cache.php */
			$full = apply_filters( 'xspeed_cache_final_html', $full );
			if ( ! is_string( $full ) || strlen( trim( $full ) ) < 255 ) {
				$full = $collected;
			}
		}

		// Bytes sent in one chunk were already minified and signed. Minify
		// strips the signature comment, so sign again only after minifying
		// or when the bytes were never signed; otherwise the stored page
		// carried two signatures.
		$minify_opts = Settings_Manager::get( 'minify' );
		$minify      = ! empty( $minify_opts['minify_html'] );
		if ( $minify ) {
			$full = self::minified_or_original( $full );
		}
		if ( $minify || ! $finished ) {
			$full = self::signed( $full );
		}

		// Per-site directory: on multisite every blog shares this tree, so
		// entries are bucketed by host to keep one site's purge from
		// sweeping the whole network. (#6)
		self::ensure_host_dir();

		// Never author a cache entry from a request that carried a query
		// string: cache_key() files it under the BARE url, so the params'
		// render would be served to every clean-URL visitor (#241).
		if ( self::query_string_blocks_write() ) {
			return;
		}

		// Same late-signal checks as finalize_buffer(). (#693)
		if ( self::donotcachepage_blocks_write()
			|| self::content_type_blocks_write( self::response_content_type() ) ) {
			return;
		}

		// Same guard as finalize_buffer(): the translation plugin's buffer
		// adds time between render and store, not less.
		if ( self::assets_purged_since( $asset_stamp ) ) {
			return;
		}

		// Same guard as finalize_buffer(), on the translated bytes. (#649)
		if ( ! Cart_Vary::may_store( $key, $full ) ) {
			return;
		}

		$file = self::cache_file_for( $key );
		$stored = self::publish_page( $file, $full, $asset_stamp );
		if ( 0 === $stored ) {
			return;
		}

		/** This action is documented in includes/class-cache.php */
		do_action( 'xspeed_flat_file_written', $file, $full );

		self::write_meta( $key, $full );
		self::prune_cart_copies( $key );

		// Static tree too, under the same gates finalize_buffer() applies —
		// otherwise deferring the write would silently cost translated pages
		// the web-server fast path and leave them on the slower drop-in.
		// The static tree cannot replay a sidecar. A file served straight by
		// the web server carries the headers baked into the rule that serves
		// the whole site — the very answer this entry exists because it
		// disagreed with. Same reasoning as the status and content-type
		// cases: what the fast path cannot replay belongs on the drop-in path.
		if ( self::static_rewrite_allowed()
			&& self::response_is_plain_html()
			&& array() === self::per_entry_edge_headers() ) {
			self::store_static( $full, $asset_stamp );
		}
	}

	/**
	 * Publish a rendered page under the asset purge boundary.
	 *
	 * The body is staged beside the target and checked against the stamp the
	 * render began with before it is renamed into place, so a reader never
	 * sees a page an assets purge has already invalidated. A purge that opens
	 * during the rename takes the page back by inode: a newer render's copy at
	 * the same path stays.
	 *
	 * @return int|false Bytes written, 0 when the purge refused it, false on a write failure.
	 */
	private static function publish_page( string $file, string $bytes, ?string $stamp ) {
		if ( self::assets_purged_since( $stamp ) ) {
			return 0;
		}
		$tmp = $file . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents -- WP_Filesystem requires admin context; page writes happen on the front end.
		$written = @file_put_contents( $tmp, $bytes, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed write is reported by the return value.
		// A short or failed write leaves nothing behind for a sweep to miss.
		if ( false === $written || strlen( $bytes ) !== $written ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- our own staged file.
			return false;
		}
		$inode = @fileinode( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- our own staged file.
		if ( self::assets_purged_since( $stamp ) || ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- atomic publish of our own cache file.
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- our own staged file.
			return self::assets_purged_since( $stamp ) ? 0 : false;
		}
		if ( self::assets_purged_since( $stamp ) ) {
			clearstatcache( true, $file );
			if ( false !== $inode && @fileinode( $file ) === $inode ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the sweep may have removed it.
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- only the file this request published.
			}
			return 0;
		}
		return $written;
	}

	/**
	 * Did a purge delete minified or combined files after $stamp was taken?
	 *
	 * @param string|null $stamp Minifier::purge_stamp() when the render began,
	 *                           or null when no snapshot was taken.
	 */
	private static function assets_purged_since( ?string $stamp ): bool {
		if ( null === $stamp || ! class_exists( '\\XSpeed\\Minifier' ) ) {
			return false;
		}
		return Minifier::purge_stamp() !== $stamp;
	}

	public static function should_cache() {
		// Reset first: a single request only reaches this once (the sole
		// caller is maybe_start_cache()), but tests and any future caller
		// must never inherit the previous request's verdict.
		self::$status_header  = '';
		self::$bypass_reason  = '';
		self::$edge_headers   = array();
		self::$per_entry_edge = null;
		// Under PHP-FPM a process serves one request and this is moot. Under
		// a persistent worker runtime it is not: without it, an answer
		// resolved from one visitor's forgeable headers would be reused for
		// every later request the worker handles.
		Edge_Provider::forget();

		$opts = Settings::get();
		if ( empty( $opts['cache_enabled'] ) ) {
			return self::bypass( 'cache-disabled' );
		}

		if ( is_user_logged_in() ) {
			return self::bypass( 'logged-in' );
		}

		if ( is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return self::bypass( 'non-frontend' );
		}

		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			return self::bypass( 'donotcachepage' );
		}

		// All exclusion knobs now owned by CacheModule.
		$cache_opts = Settings_Manager::get( 'cache' );

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'GET' !== $method ) {
			return self::bypass( 'non-get' );
		}

		// Search-results requests carry a `s` query param, which the
		// query-string gate below would normally reject as "dynamic". An
		// add-on (xspeed-pro search cache) can opt them in: when this is a
		// genuine is_search() and the filter returns true, the `s` param is
		// treated as cacheable (the search term goes into the cache key so
		// different searches stay distinct — see cache_key()).
		$cache_search = self::should_cache_search();

		// Feed opt-in is resolved BEFORE the query-string gate so query-form
		// feeds (/?feed=rss2, used on plain-permalink sites) aren't rejected
		// as "dynamic" by that gate — the `feed` param is then allowed through
		// just like the search `s` param. Feeds are excluded by default (the
		// `/feed/` pattern in excluded_urls); an add-on (xspeed-pro feed cache)
		// opts them back in via the filter. (FBS-82407 #4)
		$is_feed_request = function_exists( 'is_feed' ) && is_feed();
		/**
		 * Whether to cache the current feed request.
		 *
		 * Default false → feeds fall through to the normal URL-exclusion
		 * rules (so `/feed/` keeps them out). A listener returning true
		 * opts this feed request into caching.
		 *
		 * @param bool $cache_feed Whether to cache this feed request.
		 */
		$cache_feed = $is_feed_request && (bool) apply_filters( 'xspeed_should_cache_feed', false );

		// WordPress's virtual robots.txt (and virtual favicon) are not HTML:
		// caching one runs it through the whole HTML pipeline, which stamped
		// the footer comment onto text/plain and let HTML minification
		// collapse robots.txt to a single line — a line-based format, so
		// every directive after the first was lost and crawlers read an
		// invalid file. No opt-in filter here: there is no correct way to
		// treat these as pages. (Reported live on a customer site.)
		if ( ( function_exists( 'is_robots' ) && is_robots() )
			|| ( function_exists( 'is_favicon' ) && is_favicon() ) ) {
			return self::bypass( 'non-html' );
		}

		// A client asking for a non-HTML representation of this URL must
		// neither be handed the cached HTML nor have its answer stored. The
		// write-side gate in finalize_buffer() keeps the store clean on its
		// own; this keeps the negotiating client from receiving the page. (#693)
		if ( self::accept_wants_non_html() && ! self::markdown_variant_request() ) {
			return self::bypass( 'non-html' );
		}

		// Query string handling: anything OUTSIDE the ignored-params
		// allow-list (utm_*, fbclid, gclid by default) means a unique
		// request that we don't want to share with the canonical cache
		// entry. Skip cache rather than poison the key.
		//
		// Parse the RAW query string, NOT a sanitize_text_field() copy:
		// that filter strips percent-encoded octets (%XX), so `?%73=…`
		// would lose its `s` key here while WordPress still decodes it to
		// a search request — the gate would wave the request through and
		// cache_key() would file the search page under the bare URL,
		// letting an attacker poison the homepage cache with `/?%73=<spam>`.
		// parse_str() does its own urldecoding, matching WP's own parse, and
		// only the KEYS are used below (fed to Glob_Matcher → preg_match,
		// never echoed or executed), so no sanitization is needed here.
		$query_raw = isset( $_SERVER['QUERY_STRING'] ) ? wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see note above: parse_str() urldecodes to match WP; only keys are consumed, via preg_match, never output.
		if ( '' !== $query_raw ) {
			$ignored = is_array( $cache_opts['ignored_query_params'] ?? null ) ? $cache_opts['ignored_query_params'] : array();
			parse_str( $query_raw, $params );
			foreach ( $params as $key => $_ ) {
				// Allow the search param through when search caching is on.
				if ( $cache_search && 's' === $key ) {
					continue;
				}
				// Allow query-form feed params through when feed caching opted
				// this request in (?feed=rss2 / &withcomments=1 on feeds).
				if ( $cache_feed && in_array( $key, self::FEED_QUERY_PARAMS, true ) ) {
					continue;
				}
				if ( ! self::query_key_is_ignored( (string) $key, $ignored ) ) {
					// Slug only — never the param name, which is attacker-
					// controlled and would be reflected into a header.
					return self::bypass( 'query-param' );
				}
			}
		}

		$excluded_urls = is_array( $cache_opts['excluded_urls'] ?? null ) ? $cache_opts['excluded_urls'] : array();
		if ( ! $cache_feed && self::exclusions_match_request( $excluded_urls ) ) {
			return self::bypass( 'excluded-url' );
		}

		// `wordpress_no_cache` is a shared convention: other plugins set it
		// to ask every cache layer for a fresh page for this visitor. We use
		// the same name for our own record (sync_bypass_cookie()), so only
		// our value is ours to judge again. Any other value is an
		// instruction, and it holds whatever the excluded-cookie list says.
		// Request-scoped, so we never record it or touch the cookie. (#941)
		if ( self::has_foreign_bypass_cookie() ) {
			return self::bypass( 'no-cache-cookie' );
		}

		// Cookie-based exclusion. We only check cookie NAMES (matching
		// values would leak content-sensitive logic into the cache key
		// rules); presence of any matching cookie name skips cache.
		$excluded_cookies = is_array( $cache_opts['excluded_cookies'] ?? null ) ? $cache_opts['excluded_cookies'] : array();
		$cart_vary        = Cart_Vary::enabled();
		if ( ! empty( $excluded_cookies ) && ! empty( $_COOKIE ) ) {
			foreach ( array_keys( $_COOKIE ) as $cookie_name ) {
				// Our own bypass cookie is a RECORD of a previous verdict, not
				// evidence about this visitor, so it never gets a vote here.
				// Letting it match made the verdict self-confirming: once set,
				// it produced `excluded-cookie` forever, which re-set it, and
				// no later request could ever re-evaluate the visitor on the
				// rules that actually describe them. The web server still acts
				// on the cookie without booting PHP; when PHP does boot it is
				// authoritative and re-decides from scratch. (#218) Someone
				// else's cookie under the same name was refused above. (#941)
				if ( Server_Rules::BYPASS_COOKIE === $cookie_name ) {
					continue;
				}
				// With cart vary on, the cart's own cookies pick the copy in
				// cache_key() instead of excluding the visitor. (#649)
				if ( $cart_vary && Cart_Vary::is_cart_cookie( (string) $cookie_name ) ) {
					continue;
				}
				if ( Glob_Matcher::any_match( $excluded_cookies, (string) $cookie_name ) ) {
					return self::bypass( 'excluded-cookie' );
				}
			}
		}
		// A cart cookie we cannot key safely (no hash, a malformed one, or a
		// session with no cart) keeps the visitor out, as before.
		if ( $cart_vary && null === Cart_Vary::request_suffix() ) {
			return self::bypass( 'excluded-cookie' );
		}

		// User-agent bypass list. Substring match (not glob) since UA
		// strings have so much variation that glob anchoring rarely
		// helps and confuses users.
		$bypass_uas = is_array( $cache_opts['bypass_user_agents'] ?? null ) ? $cache_opts['bypass_user_agents'] : array();
		if ( ! empty( $bypass_uas ) ) {
			$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
			foreach ( $bypass_uas as $needle ) {
				if ( '' !== $needle && false !== stripos( $ua, (string) $needle ) ) {
					return self::bypass( 'user-agent' );
				}
			}
		}

		// Per-post override (Phase 3.4). Honored only on singular
		// post-context requests — archives / 404s / taxonomies use the
		// global policy above.
		if ( Cache_Rules::should_skip_for_post( Cache_Rules::current_post_id() ) ) {
			return self::bypass( 'post-excluded' );
		}

		/**
		 * Final say on whether the current request is cacheable.
		 *
		 * Runs at template_redirect (full WP context), so listeners may use
		 * conditional tags (is_search(), is_feed(), is_404(),
		 * wp_is_maintenance_mode(), …). The core engine has already applied
		 * its own exclusion rules and reached `true`; a listener returning
		 * false vetoes caching for this request. This is the documented
		 * extension point add-ons (xspeed-pro) hook to add their own
		 * request-level cache policy without forking the engine.
		 *
		 * Note: this gates the WRITE side. The pre-WP drop-in
		 * (advanced-cache.php) cannot run PHP filters, so request types that
		 * must never be *served* from a stale file are handled by not
		 * writing them here and/or by purging — see the conflict notes in
		 * advanced-cache.php.
		 *
		 * @param bool $should_cache Whether to cache the current request.
		 */
		if ( ! apply_filters( 'xspeed_should_cache', true ) ) {
			// One slug for every listener — a third-party callback name is
			// not ours to put in a response header. Which listener vetoed is
			// a WP_DEBUG-level question the filter itself can answer.
			return self::bypass( 'filtered' );
		}

		return true;
	}

	/**
	 * Whether the current request is a 404 we may cache.
	 *
	 * True only when: it's a genuine main-query is_404(), an add-on opted
	 * in via `xspeed_should_cache_404` (default false), and the request
	 * isn't a transient 404 we must never freeze — maintenance mode or a
	 * 404 emitted while the DB/site is in an error state. The xspeed-pro
	 * 404 cache flips the filter; Free never caches 404s on its own.
	 *
	 * The status being sent must be 404 as well. A plugin can answer a URL
	 * WordPress has no route for (llms.txt, ads.txt, a virtual sitemap):
	 * the main query is still is_404(), but the plugin sends 200 and its own
	 * body. Read from is_404() alone, that file was stored as the site's
	 * one 404 entry, served back with status 404, and handed to every
	 * unknown URL on the site as its 404 page. (#744)
	 */
	public static function should_cache_404(): bool {
		if ( ! function_exists( 'is_404' ) || ! is_404() ) {
			return false;
		}
		$status = self::response_status();
		if ( null !== $status && 404 !== $status ) {
			return false;
		}
		// Never cache a 404 served because the site is down for
		// maintenance — that screen disappears the moment maintenance
		// ends, and a cached copy would outlive it.
		if ( function_exists( 'wp_is_maintenance_mode' ) && wp_is_maintenance_mode() ) {
			return false;
		}

		/**
		 * Whether to cache the current 404 response.
		 *
		 * Default false. A listener returning true opts the (genuine)
		 * 404 into the page cache, served back for any unknown URL under
		 * one generic key. The 404 status is preserved on the HIT.
		 *
		 * @param bool $cache_404 Whether to cache this 404.
		 */
		return (bool) apply_filters( 'xspeed_should_cache_404', false );
	}

	/**
	 * Whether the current request is an internal search-results page we
	 * may cache.
	 *
	 * True only when: it's a genuine main-query is_search() with a
	 * non-empty term, and an add-on opted in via `xspeed_should_cache_search`
	 * (default false). The search term is folded into the cache key (see
	 * search_term() / cache_key()) so different searches stay distinct.
	 * The xspeed-pro search cache flips the filter; Free never caches
	 * search results on its own.
	 */
	/**
	 * Whether this response was rendered for a query string and therefore
	 * must not be STORED under the bare-URL key.
	 *
	 * should_cache() lets a request through when every key is on the
	 * `ignored_query_params` allow-list, and cache_key() then drops the
	 * query string so `/post` and `/post?utm_source=x` share one entry.
	 * Sharing on READ is the point of the allow-list and stays. Sharing on
	 * WRITE is a cache-poisoning vector: the response was rendered *with*
	 * those params, and WordPress reflects REQUEST_URI into form actions,
	 * share links, canonical helpers and plugin smart tags. One anonymous
	 * GET to a cold URL therefore freezes an attacker-chosen variant under
	 * the clean URL's key, served for the whole TTL by the drop-in and by
	 * the web server — neither of which runs these checks (issue #241).
	 *
	 * The allow-list keeps its benefit: a visitor arriving on
	 * `?utm_source=…` is still SERVED the canonical cached entry. Only the
	 * write is skipped, so the entry is authored by a clean request.
	 *
	 * This is the same reasoning as the `should_cache_search()` guard in
	 * store_static() (#191), generalised to the allow-listed params.
	 */
	public static function request_has_query_string(): bool {
		$query = isset( $_SERVER['QUERY_STRING'] )
			? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only tested for emptiness; never echoed, stored or used as a path.
			: '';

		return '' !== trim( $query );
	}

	/**
	 * Media types a client can ask for on an HTML URL to get another
	 * representation of the same page. Matched as substrings of the Accept
	 * header. The drop-in and the Apache rule carry a fixed copy
	 * (`markdown`), because neither can run this filter.
	 */
	public const NON_HTML_ACCEPT_TYPES = array( 'text/markdown', 'text/x-markdown' );

	/**
	 * WordPress's JSON media-type detector, also used before core loads.
	 * Keep the fixed drop-in copy in step with this pattern.
	 */
	public const JSON_MEDIA_TYPE_PATTERN = '~(^|\s|,)application/([\w!#\$&-\^\.\+]+\+)?json(\+oembed)?($|\s|;|,)~i';

	/** A JSON request can produce HTML with frontend assets omitted (#776). */
	public static function request_wants_json(): bool {
		foreach ( array( 'HTTP_ACCEPT', 'CONTENT_TYPE' ) as $key ) {
			// Header values are matched only, never echoed or used as paths.
			if ( isset( $_SERVER[ $key ] ) && preg_match( self::JSON_MEDIA_TYPE_PATTERN, (string) $_SERVER[ $key ] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				return true;
			}
		}
		return false;
	}

	/**
	 * Does the request's Accept header ask for a non-HTML representation?
	 */
	public static function accept_wants_non_html(): bool {
		if ( self::request_wants_json() ) {
			return true;
		}
		$accept = isset( $_SERVER['HTTP_ACCEPT'] )
			? strtolower( (string) wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- substring-tested only; never echoed, stored or used as a path.
			: '';
		if ( '' === $accept ) {
			return false;
		}

		/**
		 * Filter: xspeed_non_html_accept_types
		 *
		 * Media types that, when named in the Accept header, mean the client
		 * wants something other than the cached HTML page.
		 *
		 * @param string[] $types Lower-case media types.
		 */
		$types = (array) apply_filters( 'xspeed_non_html_accept_types', self::NON_HTML_ACCEPT_TYPES );
		foreach ( $types as $type ) {
			if ( is_string( $type ) && '' !== $type && false !== strpos( $accept, strtolower( $type ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Has the site opted into caching Markdown answers separately?
	 *
	 * Off by default. The drop-in reads the same choice from the
	 * `.cache-markdown` flag, see sync_markdown_flag().
	 */
	public static function markdown_cache_enabled(): bool {
		$opts = Settings_Manager::get( 'cache' );
		return ! empty( $opts['cache_markdown'] );
	}

	/**
	 * Is this a Markdown request that gets its own `|md` cache entry?
	 *
	 * Matches `markdown` in the Accept header, the same test the drop-in
	 * and the Apache rule make, so all three agree on which requests are
	 * the variant.
	 */
	public static function markdown_variant_request(): bool {
		if ( self::request_wants_json() ) {
			return false;
		}
		$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? (string) $_SERVER['HTTP_ACCEPT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- substring-tested only; never echoed, stored or used as a path.
		if ( false === stripos( $accept, 'markdown' ) ) {
			return false;
		}
		return self::markdown_cache_enabled();
	}

	/**
	 * Is $content_type a Markdown media type?
	 *
	 * @param string $content_type Response Content-Type.
	 */
	public static function is_markdown_type( string $content_type ): bool {
		$type = strtolower( trim( explode( ';', $content_type )[0] ) );
		return 'text/markdown' === $type || 'text/x-markdown' === $type;
	}

	/**
	 * Was DONOTCACHEPAGE defined after should_cache() ran?
	 */
	public static function donotcachepage_blocks_write(): bool {
		return defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE;
	}

	/**
	 * The Content-Type this response is about to be sent with, or '' when
	 * nothing set one (PHP then sends its text/html default).
	 */
	public static function response_content_type(): string {
		$content_type = '';
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				$content_type = trim( substr( $header, strlen( 'content-type:' ) ) );
			}
		}
		return $content_type;
	}

	/**
	 * Would storing a response of $content_type under this URL's key poison it?
	 *
	 * JSON requests are never storable, even when the response is HTML.
	 * Other HTML is storable. Anything else (Markdown, JSON, XML, plain
	 * text) is storable only where the URL itself is non-HTML: an opted-in
	 * feed or a core sitemap, whose type the .meta sidecar replays. Elsewhere
	 * a non-HTML body means a plugin negotiated another representation of an
	 * HTML page, and cache_key() has no way to keep the two apart. (#693)
	 *
	 * @param string $content_type Response Content-Type ('' = PHP default).
	 */
	public static function content_type_blocks_write( string $content_type ): bool {
		if ( self::request_wants_json() ) {
			return true;
		}
		$type = strtolower( trim( explode( ';', $content_type )[0] ) );
		if ( '' === $type || 'text/html' === $type || 'application/xhtml+xml' === $type ) {
			return false;
		}

		$non_html_url = ( function_exists( 'is_feed' ) && is_feed()
				&& (bool) apply_filters( 'xspeed_should_cache_feed', false ) )
			|| ( function_exists( 'get_query_var' )
				&& ( '' !== (string) get_query_var( 'sitemap' ) || '' !== (string) get_query_var( 'sitemap-stylesheet' ) ) );

		/**
		 * Filter: xspeed_cache_non_html_allowed
		 *
		 * Whether a non-HTML response may be stored for this request. Default
		 * true only for opted-in feeds and core sitemaps.
		 *
		 * @param bool   $allowed      Whether to store it.
		 * @param string $content_type The response Content-Type.
		 */
		return ! (bool) apply_filters( 'xspeed_cache_non_html_allowed', $non_html_url, $content_type );
	}

	/**
	 * Whether this request's query string is empty or holds only params the
	 * cache ignores (`ignored_query_params`, utm_* and the like), so the
	 * page is the one the bare URL serves.
	 *
	 * The same test should_cache() applies, without its search and feed
	 * exceptions: those are keyed apart from the bare URL.
	 */
	public static function query_has_only_ignored_params(): bool {
		$query_raw = isset( $_SERVER['QUERY_STRING'] ) ? wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- as in should_cache(): only keys are read, via preg_match.
		if ( '' === trim( (string) $query_raw ) ) {
			return true;
		}
		$cache_opts = Settings_Manager::get( 'cache' );
		$ignored    = is_array( $cache_opts['ignored_query_params'] ?? null ) ? $cache_opts['ignored_query_params'] : array();
		parse_str( (string) $query_raw, $params );
		foreach ( $params as $key => $_ ) {
			if ( ! self::query_key_is_ignored( (string) $key, $ignored ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Would authoring a cache entry from THIS request file a query-string
	 * render under the bare URL?
	 *
	 * The one predicate both write sites ask, so they cannot drift.
	 *
	 * Two shapes are exempt because cache_key() does NOT drop their query —
	 * it folds the distinguishing part into the key, so each variant gets
	 * its own entry and none is filed under the bare URL:
	 *
	 *   - searches, keyed by `|s=<term>` (#191)
	 *   - feeds, keyed by `|feed=<type>` — `/?feed=rss2` is the ONLY feed URL
	 *     core generates on plain permalinks, so treating it as poisonable
	 *     made feed caching a no-op on exactly the sites that need it
	 *
	 * @return bool True when the write must be skipped.
	 */
	public static function query_string_blocks_write(): bool {
		if ( ! self::request_has_query_string() ) {
			return false;
		}

		if ( self::should_cache_search() ) {
			return false;
		}

		// Feed caching is opt-in, via the same filter should_cache() reads
		// to admit the feed params in the first place.
		if ( function_exists( 'is_feed' ) && is_feed()
			&& (bool) apply_filters( 'xspeed_should_cache_feed', false )
		) {
			return false;
		}

		return true;
	}

	public static function should_cache_search(): bool {
		if ( ! function_exists( 'is_search' ) || ! is_search() ) {
			return false;
		}
		// Empty search (`?s=`) renders the same as a normal archive and
		// carries no term to key on — let it fall through to the usual
		// rules rather than caching an ambiguous entry.
		if ( '' === self::search_term() ) {
			return false;
		}

		/**
		 * Whether to cache the current search-results request.
		 *
		 * Default false. A listener returning true opts the search page
		 * into the cache, keyed by the normalized search term.
		 *
		 * @param bool $cache_search Whether to cache this search request.
		 */
		return (bool) apply_filters( 'xspeed_should_cache_search', false );
	}

	/**
	 * The current request's normalized search term, or '' if none. Reads
	 * the raw `s` query param (works on the pre-WP drop-in path too, where
	 * get_search_query() isn't available), trims + lowercases so
	 * "WordPress" and "wordpress" share one entry, and collapses internal
	 * whitespace.
	 */
	public static function search_term(): string {
		$raw = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only cache-key derivation from a public search param; no state change.
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		$raw = preg_replace( '/\s+/', ' ', $raw );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $raw ) : strtolower( $raw );
	}

	/**
	 * Is this query-string key on the ignored-params allow-list? Supports
	 * globs (`utm_*` matches `utm_source`, `utm_medium`, etc.) so users
	 * don't have to enumerate every UTM variant, and `~regex`.
	 *
	 * Matching is whole-name, not "contains" — a param name is an
	 * identifier, not a path. Under the old contains match the shipped
	 * default `ref` also swallowed `preference`, `product_ref` and
	 * `referrer`: those params were dropped from the cache key, so
	 * `/shop?preference=1` was served — and, on a cold entry, WRITTEN as —
	 * `/shop`. Same for `_ga` vs `_gallery`, and for the unanchored
	 * `~utm_…` default vs `my_utm_source`. A param name that is genuinely
	 * unknown now bypasses the cache, which is the safe direction.
	 */
	private static function query_key_is_ignored( string $key, array $ignored ): bool {
		if ( in_array( $key, self::NEVER_IGNORED_QUERY_PARAMS, true ) ) {
			return false;
		}
		return Glob_Matcher::any_match_name( $ignored, $key );
	}

	/**
	 * Query params no ignored-params entry can match, glob or regex.
	 *
	 * A measuring request asks for the page as it is before optimisation
	 * (`xspeed_css=off`), with a one-time value (`xspeed_nc`) so no cache
	 * has a copy of it. The answer must be rendered for that request. A
	 * list entry such as `xspeed_*` or `*` would make both params
	 * decoration: the drop-in would serve the canonical, already-optimised
	 * entry before any plugin loads, and the measurement would describe
	 * the optimised page instead of the source.
	 */
	public const NEVER_IGNORED_QUERY_PARAMS = array( 'xspeed_css', 'xspeed_nc' );

	/**
	 * The params a query-form feed may carry (`/?feed=rss2`) once feed
	 * caching has opted the request in. should_cache() lets them through,
	 * and serves_query_variant() holds a HIT that carries one.
	 */
	private const FEED_QUERY_PARAMS = array( 'feed', 'withcomments', 'withoutcomments' );

	/**
	 * The one spelling of a URL path that every cache key is built from.
	 *
	 * WordPress stores a non-ASCII slug percent-encoded, so a page called
	 * `關於我們` is requested as `/%e9%97%9c%e6%96%bc%e6%88%91%e5%80%91/`. The
	 * same page also arrives as `/%E9%97%9C…/` (what a browser sends for an
	 * address typed or pasted into it) and as raw UTF-8 bytes. WordPress
	 * renders the same page for all three, so they get one key: escapes are
	 * lowercased (WordPress's own spelling, so a permalink comes back
	 * unchanged) and any byte outside printable ASCII is escaped the same way.
	 * Null bytes are dropped, as the drop-in does.
	 *
	 * Nothing is decoded. `/ab%6Fut/` stays a separate entry from `/about/`.
	 * Only spellings of the same bytes are merged, because merging spellings
	 * WordPress may route differently would let one page be served for
	 * another. A printable-ASCII path with no escapes comes back unchanged,
	 * so ordinary pages keep the keys they had.
	 *
	 * The path used to go through sanitize_text_field(), which deletes every
	 * `%XX` octet: `/第九屆-當代藝術-tagboat-award-特展/` was keyed as
	 * `/--tagboat-award-/`, every page whose slug differed only in non-ASCII
	 * characters shared one entry, and an all-non-ASCII slug became `//`,
	 * which store_static() wrote over the home page's static file.
	 *
	 * The drop-in carries a copy of this transform, because it runs before
	 * WordPress and this class load. Change both together.
	 *
	 * @param string $path A URL path, without the query string.
	 */
	public static function normalize_path( string $path ): string {
		return self::path_with_escape_case( $path, false );
	}

	/** @see Cache_Ops::escape_spellings() */
	public static function escape_spellings( string $path ): array {
		return Cache_Ops::escape_spellings( $path );
	}

	/**
	 * normalize_path() with the escapes in the case asked for.
	 *
	 * @param string $path  A URL path, without the query string.
	 * @param bool   $upper Upper-case escapes, or lower (the key's spelling).
	 */
	protected static function path_with_escape_case( string $path, bool $upper ): string {
		return (string) preg_replace_callback(
			'/%[0-9a-fA-F]{2}|[^\x21-\x7E]/',
			static function ( array $m ) use ( $upper ): string {
				$escape = '%' === $m[0][0] ? $m[0] : sprintf( '%%%02x', ord( $m[0] ) );
				return $upper ? strtoupper( $escape ) : strtolower( $escape );
			},
			str_replace( "\0", '', $path )
		);
	}

	/** @see Cache_Ops::encode_non_ascii() */
	protected static function encode_non_ascii( string $value ): string {
		return Cache_Ops::encode_non_ascii( $value );
	}

	/**
	 * Where a URL path lives in the static tree, relative to the host
	 * directory, with a leading slash and no trailing one ('' for the home
	 * page). Null when the path must not be written there.
	 *
	 * Decoded, because that is what the web server looks up: nginx builds the
	 * file name from `$uri` and Apache from `%{REQUEST_URI}`, and both hold
	 * the decoded path. A file stored under the encoded name is never found.
	 *
	 * Decoding is only safe for the escapes WordPress itself writes, which
	 * encode the bytes of non-ASCII letters (0x80 and up). An escaped ASCII
	 * byte is refused, because the server decodes it before the lookup:
	 * `%2F` would become a directory, `%2E%2E` a parent, and `%6F` would
	 * make `/ab%6Fut/` and `/about/` share one file although they are
	 * separate cache entries. The decoded path must also be valid UTF-8, with
	 * no control byte, backslash or `%`, no `..` anywhere and no `.`
	 * segment. A refused page is still cached by the drop-in; it only loses
	 * the no-PHP path.
	 *
	 * @param string $path A URL path, without the query string.
	 */
	public static function static_path( string $path ): ?string {
		if ( '' === $path || false !== strpos( $path, "\0" ) ) {
			return null;
		}
		if ( preg_match_all( '/%([0-9a-fA-F]{2})/', $path, $escapes ) ) {
			foreach ( $escapes[1] as $hex ) {
				if ( hexdec( $hex ) < 0x80 ) {
					return null;
				}
			}
		}
		$decoded = rawurldecode( $path );
		if ( 1 !== preg_match( '//u', $decoded ) || preg_match( '/[\x00-\x1f\x7f\\\\%]/', $decoded ) ) {
			return null;
		}
		$decoded = (string) preg_replace( '#/+#', '/', $decoded );
		if ( false !== strpos( $decoded, '..' ) || preg_match( '#(^|/)\.(/|$)#', $decoded ) ) {
			return null;
		}
		return rtrim( $decoded, '/' );
	}

	/**
	 * The request URI the visitor asked for, raw, or null when there is none.
	 *
	 * A plugin may rewrite REQUEST_URI to route the request: TranslatePress
	 * maps a translated slug back to the original one. The drop-in and
	 * purge_url() only ever see the URL as asked, so a key built from the
	 * rewritten value can never be found again (#832). XSPEED_REQUEST_URI
	 * holds the value from before any plugin ran: the drop-in defines it,
	 * and xspeed.php does when the drop-in did not run. Where nothing
	 * rewrites REQUEST_URI the two are the same string, so the key does not
	 * change.
	 *
	 * Not unslashed: both capture points run before wp_magic_quotes() adds
	 * the slashes that the live read below takes off again.
	 */
	public static function request_uri(): ?string {
		if ( defined( 'XSPEED_REQUEST_URI' ) ) {
			return (string) XSPEED_REQUEST_URI;
		}
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw by design; every caller normalizes or filters it before use (see request_path()).
		return (string) wp_unslash( $_SERVER['REQUEST_URI'] );
	}

	/**
	 * The current request's path, normalized, without the query string.
	 *
	 * Built from request_uri(), so it names the URL the visitor asked for
	 * even after a plugin rewrote REQUEST_URI.
	 *
	 * @param string $fallback Returned when the server sent no REQUEST_URI.
	 */
	private static function request_path( string $fallback = '' ): string {
		$uri = self::request_uri();
		if ( null === $uri ) {
			return $fallback;
		}
		// normalize_path() is the sanitizer. sanitize_text_field() deletes percent-encoded octets and broke every non-ASCII slug (see normalize_path()). The value is hashed, matched, or checked by static_path() before it touches the disk.
		return self::normalize_path( (string) strtok( $uri, '?' ) );
	}

	/**
	 * The paths an exclusion is matched against: the path as asked and, when
	 * a plugin rewrote REQUEST_URI, the rewritten one too. An entry written
	 * for either slug keeps excluding the page, so capturing the URI never
	 * caches a page that was excluded before (#832).
	 *
	 * @return string[]
	 */
	private static function exclusion_paths(): array {
		$paths = array( self::request_path() );
		if ( defined( 'XSPEED_REQUEST_URI' ) && isset( $_SERVER['REQUEST_URI'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalize_path() is the sanitizer; the path is only matched.
			$live = self::normalize_path( (string) strtok( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), '?' ) );
			if ( $live !== $paths[0] ) {
				$paths[] = $live;
			}
		}
		return $paths;
	}

	/**
	 * Does an exclusion list match this request under any of its paths?
	 *
	 * @param string[] $patterns Exclusion entries.
	 */
	private static function exclusions_match_request( array $patterns ): bool {
		foreach ( self::exclusion_paths() as $path ) {
			if ( self::path_matches_exclusions( $patterns, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An Excluded URLs entry with its escapes in lower case.
	 *
	 * The request path is matched in normalize_path()'s spelling, so an entry
	 * copied from Chrome's address bar (`/%E8%81%AF…/`) never matched it.
	 * Only `%XX` sequences change; the rest of the entry, including a `~`
	 * regex, is left as typed.
	 *
	 * @param string $pattern One Excluded URLs entry.
	 */
	public static function normalize_exclusion( string $pattern ): string {
		return (string) preg_replace_callback(
			'/%[0-9a-fA-F]{2}/',
			static function ( array $m ): string {
				return strtolower( $m[0] );
			},
			$pattern
		);
	}

	/**
	 * Does an exclusion list match this path, in either spelling?
	 *
	 * An admin may paste an exclusion as `/購物車`, as WordPress spells it, or
	 * as Chrome shows it in upper case. The entry's escapes are lowercased to
	 * match the path, and the decoded path is tried too, which is also what
	 * the nginx rule matches (`$uri` is decoded).
	 *
	 * @param string[] $patterns Exclusion entries.
	 * @param string   $path     Output of normalize_path().
	 */
	private static function path_matches_exclusions( array $patterns, string $path ): bool {
		$patterns = array_map(
			static function ( $pattern ): string {
				return self::normalize_exclusion( (string) $pattern );
			},
			$patterns
		);
		if ( Glob_Matcher::any_match( $patterns, $path ) ) {
			return true;
		}
		$decoded = rawurldecode( $path );
		return $decoded !== $path && Glob_Matcher::any_match( $patterns, $decoded );
	}

	/**
	 * Whether this request's path matches an Excluded URLs list, by the
	 * page cache's own rule. Turbo Render asks it when it buffers the page
	 * itself (page cache off), so both read an entry the same way.
	 *
	 * @param string[] $patterns Exclusion entries.
	 */
	public static function request_matches_exclusions( array $patterns ): bool {
		return self::exclusions_match_request( $patterns );
	}

	public static function cache_key() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : 'default';

		// Cacheable 404s share ONE generic per-host entry — keying them by
		// URL would let a scanner flood (millions of random paths) bloat
		// the cache with identical 404 bodies. Both the write and the HIT
		// lookup run through here, so they agree on the key automatically.
		// A Markdown request gets its own entry beside the HTML one. It is
		// never a shared 404 entry: finalize_buffer() stores only a 200
		// Markdown answer under this key.
		$variant = self::markdown_variant_request() ? '|md' : '';

		// A shopper's copy, when cart vary is on: '' for everyone else. It
		// goes after the md5 so purge_url() can find every cart's copy of a
		// page with one glob. (#649)
		$cart = (string) Cart_Vary::request_suffix();

		if ( '' === $variant && self::should_cache_404() ) {
			return md5( $host . '|404' ) . $cart;
		}

		// Strip the query string from the key so /post and /post?utm_*=…
		// share the same cache entry. should_cache() above already
		// rejected requests with non-ignored params, so by the time we
		// build the key the only params left are safe to drop.
		$uri = self::request_path( '/' );

		// Optional device bucket: when mobile_separate is on, mobile and
		// desktop responses live in different cache files so themes that
		// serve different HTML by device (AMP, WPtouch, Jetpack mobile)
		// can't poison each other.
		$device = self::device_suffix();

		// Search-results requests fold the normalized term into the key so
		// /?s=foo and /?s=bar get distinct entries (the query string is
		// otherwise stripped above). Only added when search caching opted
		// in, so non-search URLs are unaffected.
		$search = self::should_cache_search() ? '|s=' . self::search_term() : '';

		// Query-form feeds (/?feed=rss2 vs /?feed=atom) share the same path
		// once the query is stripped, so fold the feed type into the key to
		// keep the flavors distinct. Pretty-permalink feeds (/feed/rss/) carry
		// the type in $uri already and are unaffected. (FBS-82407 #4)
		$feed = '';
		if ( function_exists( 'is_feed' ) && is_feed() && function_exists( 'get_query_var' ) ) {
			$feed_type = (string) get_query_var( 'feed' );
			if ( '' !== $feed_type ) {
				$feed = '|feed=' . preg_replace( '/[^a-z0-9]/i', '', $feed_type );
			}
		}

		return md5( $host . $uri . $device . $search . $feed . $variant ) . $cart;
	}

	/**
	 * The device suffix of this request's cache key: '' while one copy
	 * serves every device, else the suffix of the copy this request gets
	 * (see Cache_Devices). Listing-page records key on it too, so a record
	 * and the entry it describes always agree.
	 */
	public static function device_suffix(): string {
		// One copy for every device, the usual case, without the read plan.
		if ( false === Settings_Manager::plain_field( 'cache', 'mobile_separate' ) ) {
			return Cache_Devices::SHARED_SUFFIX;
		}
		$opts = self::cache_settings();
		if ( ! Cache_Devices::split( $opts ) ) {
			return Cache_Devices::SHARED_SUFFIX;
		}
		// A request through an edge that keeps a copy per device goes in the
		// copy that edge keys it under: by the user-agent, by Cloudflare's
		// rules. See edge_device_trusted().
		$edge = self::edge_device_bucket();
		if ( '' !== $edge ) {
			return $edge;
		}
		// Tablets first, and only while they have a copy of their own: with
		// `tablet_separate` off a tablet goes wherever the phone test sends
		// it, exactly as before tablets had a copy.
		if ( Cache_Devices::tablet_split( $opts ) && self::is_tablet_request() ) {
			return Cache_Devices::suffix( Cache_Devices::TABLET );
		}
		return Cache_Devices::suffix( self::is_mobile_request() ? Cache_Devices::MOBILE : Cache_Devices::DESKTOP );
	}

	/** The cache module's settings, always as an array. */
	protected static function cache_settings(): array {
		$opts = Settings_Manager::get( 'cache' );
		return is_array( $opts ) ? $opts : array();
	}

	/**
	 * The device copies the cache keeps now, in purge order: an empty list
	 * while one copy serves every device, else 'mobile', 'desktop' and,
	 * with Separate tablet cache on, 'tablet' between them.
	 *
	 * @return string[] Cache_Devices::MOBILE, ::TABLET, ::DESKTOP.
	 */
	public static function device_list(): array {
		return Cache_Devices::active( self::cache_settings() );
	}

	/** @see Cache_Ops::tablet_renders_as() */
	public static function tablet_renders_as(): string {
		return Cache_Ops::tablet_renders_as();
	}

	/**
	 * Mobile, tablet or desktop for a user-agent, in Cloudflare's words.
	 * See Cache_Devices::from_user_agent() for the two rule sets.
	 *
	 * @param string      $ua               The raw user-agent.
	 * @param string|null $sec_ch_ua_mobile The Sec-CH-UA-Mobile value, null when absent. Ignored by edge rules.
	 * @param bool        $edge_rules       Cloudflare's published rules instead of the origin's.
	 */
	public static function device_from_user_agent( string $ua, ?string $sec_ch_ua_mobile = null, bool $edge_rules = false ): string {
		return Cache_Devices::from_user_agent( $ua, $sec_ch_ua_mobile, $edge_rules );
	}

	/**
	 * The cache-key suffix for a device class ('mobile', 'tablet' or
	 * 'desktop', as device_from_user_agent() returns): 'mobile' is '|m',
	 * 'desktop' is '|d', and 'tablet'
	 * is '|t' while Separate tablet cache is on, else the suffix of the copy
	 * `tablet_renders_as` names. An empty or unknown value returns '': no
	 * answer, so use the origin's own detection. Whether to key by device at
	 * all is the caller's decision; this does not read `mobile_separate`.
	 */
	public static function bucket_for_device( string $device ): string {
		return Cache_Devices::bucket_for_device( $device, self::cache_settings() );
	}

	/**
	 * Does the edge in front keep one copy of each page per device?
	 *
	 * True means the edge stores a copy per Cloudflare device type
	 * (`CF-Device-Type`), keyed on the user-agent by Cloudflare's published
	 * rules, and sends that header to the origin. Only then may a page cached
	 * per device go to the edge, because each device gets its own copy there.
	 *
	 * Means nothing with Separate Mobile Cache off: one page serves every
	 * device, there is no hold to lift, and the filter is not asked.
	 *
	 * Asked fresh on every call. An add-on's answer can change within a
	 * request (the request that switches keying on re-bakes the drop-in), and
	 * wp_is_mobile() can be called before the add-on has hooked in.
	 *
	 * @param string $context `request`, `store` or `bake`.
	 */
	public static function edge_keys_by_device( string $context = 'request' ): bool {
		if ( ! self::mobile_cache_splits_html() ) {
			return false;
		}

		/**
		 * Filter: xspeed_edge_keys_by_device
		 *
		 * Return true when the edge in front of this site keeps one copy per
		 * Cloudflare device type and sends `CF-Device-Type`. Read only while
		 * Separate Mobile Cache is on.
		 *
		 * @param bool   $keyed   Default false.
		 * @param string $context `request`, `store` or `bake`.
		 */
		return (bool) apply_filters( 'xspeed_edge_keys_by_device', false, $context );
	}

	/**
	 * Did this request come through an edge that keeps a copy per device?
	 *
	 * All of: the keying filter says yes, Separate Mobile Cache is on, the
	 * request carries a non-empty `CF-Device-Type`, its `CF-Ray` has
	 * Cloudflare's shape, and nothing has shown the edge to be ignoring
	 * device type lately (see note_edge_unkeyed()).
	 *
	 * A client can send both headers, and Cloudflare passes a client's
	 * `CF-Device-Type` through when it is not keying. So trust never reads
	 * the header's value. The copy and the render follow the user-agent, by
	 * the same rules Cloudflare keys on, and a forged header cannot put one
	 * device's page in another device's copy.
	 */
	public static function edge_device_trusted(): bool {
		if ( self::$edge_render_untrusted || ! self::edge_device_signal() ) {
			return false;
		}
		return ! self::edge_unkeyed_recently() && self::edge_keys_by_device( 'request' );
	}

	/**
	 * The copy a trusted request belongs in, by Cloudflare's user-agent
	 * rules, or '' when the request is not trusted.
	 */
	public static function edge_device_bucket(): string {
		if ( ! self::edge_device_trusted() ) {
			return '';
		}
		return self::bucket_for_device( self::device_from_user_agent( self::raw_user_agent(), null, true ) );
	}

	/** @see Cache_Ops::edge_device_dropin() */
	public static function edge_device_dropin(): array {
		return Cache_Ops::edge_device_dropin();
	}

	/**
	 * Hook filter_wp_is_mobile() for a request that carries the edge's
	 * device signal, so the page is built as the copy it is stored in.
	 * Whether the request is trusted is decided when wp_is_mobile() runs,
	 * because the keying filter may not be hooked yet at boot. A request
	 * without the signal hooks nothing.
	 */
	public static function register_edge_device_render(): void {
		// Stored read: this runs from CacheModule::boot(), before `init`.
		$opts = self::stored_cache_opts();
		if ( ! function_exists( 'add_filter' ) || ! Cache_Devices::split( $opts ) || ! self::edge_device_signal() ) {
			return;
		}
		add_filter( 'wp_is_mobile', array( self::class, 'filter_wp_is_mobile' ), 999 );
	}

	/** @see Cache_Ops::reset_edge_render() */
	public static function reset_edge_render(): void {
		Cache_Ops::reset_edge_render();
	}

	/** Does the request carry `CF-Device-Type` and a Cloudflare-shaped `CF-Ray`? */
	private static function edge_device_signal(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only tested for being non-empty, never stored or echoed.
		$type = isset( $_SERVER['HTTP_CF_DEVICE_TYPE'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_CF_DEVICE_TYPE'] ) ) : '';
		return '' !== $type && self::cf_ray_well_formed();
	}

	/** Does the request carry a `CF-Ray` of Cloudflare's shape? */
	private static function cf_ray_well_formed(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched against a fixed pattern, never stored or echoed.
		$ray = isset( $_SERVER['HTTP_CF_RAY'] ) ? (string) wp_unslash( $_SERVER['HTTP_CF_RAY'] ) : '';
		return (bool) preg_match( Edge_Provider::CF_RAY_PATTERN, $ray );
	}

	/** The user-agent as sent, read the way the drop-in reads it. */
	private static function raw_user_agent(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched against fixed patterns, never stored or echoed. sanitize_text_field() would collapse the spaces the patterns read.
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
	}

	/**
	 * Record that a cacheable request came through Cloudflare without
	 * `CF-Device-Type` while the filter says the edge keys by device.
	 *
	 * A keyed edge sends the header with every request it could cache, so
	 * such a request means the filter is stale: keying was switched off at
	 * the edge and the add-on behind the filter has not caught up. Until then
	 * a client could send its own `CF-Device-Type` (Cloudflare passes it
	 * through when it is not keying) and lift the hold on a response the
	 * edge would store as the one shared copy. So no request is trusted for
	 * EDGE_DEVICE_UNKEYED_FOR seconds after this evidence. On a site whose
	 * edge really stopped keying, ordinary visitors keep refreshing it.
	 *
	 * A zero-byte file, because the drop-in reads and writes the same one.
	 * Refreshed at most once a minute.
	 */
	private static function note_edge_unkeyed(): void {
		if ( ! defined( 'XSPEED_CACHE_DIR' ) ) {
			return;
		}
		$flag = XSPEED_CACHE_DIR . '/' . self::EDGE_DEVICE_UNKEYED_FLAG;
		clearstatcache( true, $flag );
		if ( file_exists( $flag ) && time() - (int) filemtime( $flag ) < 60 ) {
			return;
		}
		if ( ! is_dir( XSPEED_CACHE_DIR ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.PHP.NoSilencedErrors.Discouraged -- a marker the pre-WP drop-in reads with filemtime(); must be a plain file, not WP_Filesystem.
		@touch( $flag );
	}

	/** Has a request shown the edge to be ignoring device type lately? */
	private static function edge_unkeyed_recently(): bool {
		if ( ! defined( 'XSPEED_CACHE_DIR' ) ) {
			return false;
		}
		$flag = XSPEED_CACHE_DIR . '/' . self::EDGE_DEVICE_UNKEYED_FLAG;
		clearstatcache( true, $flag );
		return file_exists( $flag ) && time() - (int) filemtime( $flag ) < self::EDGE_DEVICE_UNKEYED_FOR;
	}

	/**
	 * May `mobile-split` be lifted in this context?
	 *
	 * - `bake` trusts the filter: there is no request to read, and the
	 *   drop-in adds the hold back per request (edge_device_dropin()).
	 * - `store` trusts the filter too. The hold belongs to the request, not
	 *   the stored page; written into the page's sidecar it would be replayed
	 *   to trusted requests as well. The serve paths hold untrusted requests
	 *   for themselves.
	 * - `request` needs a trusted request. A cacheable request through
	 *   Cloudflare without the header is also recorded as evidence the edge
	 *   is not keying.
	 */
	private static function edge_lifts_device_hold( string $status, string $context ): bool {
		if ( 'bake' === $context ) {
			return ! self::$baking_device_hold && self::edge_keys_by_device( 'bake' );
		}
		if ( 'store' === $context ) {
			return self::edge_keys_by_device( 'store' );
		}
		if ( self::edge_device_signal() ) {
			return self::edge_device_trusted();
		}
		if ( 'BYPASS' !== $status && self::cf_ray_well_formed() && self::edge_keys_by_device( 'request' ) ) {
			self::note_edge_unkeyed();
		}
		return false;
	}

	/**
	 * Is this request from a tablet, by the origin's tablet pattern? Reads
	 * the user-agent raw, as the drop-in does, so both see the same string.
	 */
	private static function is_tablet_request(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched against a fixed pattern, never stored or echoed. sanitize_text_field() would collapse the spaces the pattern reads.
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
		return Cache_Devices::is_tablet_user_agent( $ua );
	}

	/**
	 * Build a trusted edge request's page as the copy the edge keys it under
	 * (see edge_device_trusted()), and a tablet's page as
	 * `tablet_renders_as` says. Hooked on `wp_is_mobile` while tablets have
	 * a copy of their own or a request carries the edge's device signal, so a theme
	 * branching on wp_is_mobile() renders the same page for every tablet and
	 * the tablet copy never holds whichever variant arrived first. Other
	 * requests keep core's answer.
	 *
	 * @param bool $is_mobile Core's answer.
	 */
	public static function filter_wp_is_mobile( $is_mobile ) {
		// Stored read: wp_is_mobile() can run before `init`, and the schema
		// path translates labels (see stored_cache_opts()).
		$opts = self::stored_cache_opts();
		// A trusted edge request is built as the copy the edge keys it
		// under, so the edge copy, the origin file and the page agree.
		if ( Cache_Devices::split( $opts ) && self::edge_device_trusted() ) {
			$bucket = Cache_Devices::bucket_for_device(
				self::device_from_user_agent( self::raw_user_agent(), null, true ),
				$opts
			);
			if ( Cache_Devices::suffix( Cache_Devices::TABLET ) === $bucket ) {
				return Cache_Devices::MOBILE === Cache_Devices::tablet_renders_as( $opts );
			}
			return Cache_Devices::suffix( Cache_Devices::MOBILE ) === $bucket;
		}
		// Built by the origin's answer while the signal is present: keep the
		// request untrusted, so it is stored and held as that copy too.
		if ( Cache_Devices::split( $opts ) && self::edge_device_signal() ) {
			self::$edge_render_untrusted = true;
		}
		if ( Cache_Devices::tablet_split( $opts ) && self::is_tablet_request() ) {
			return Cache_Devices::MOBILE === Cache_Devices::tablet_renders_as( $opts );
		}
		return $is_mobile;
	}

	/**
	 * Hook filter_wp_is_mobile() when tablets have a copy of their own.
	 * With Separate tablet cache off nothing is hooked, and wp_is_mobile()
	 * answers exactly as core does.
	 */
	public static function register_tablet_render(): void {
		// Stored read: this runs from CacheModule::boot(), before `init`.
		if ( ! function_exists( 'add_filter' ) || ! Cache_Devices::tablet_split( self::stored_cache_opts() ) ) {
			return;
		}
		add_filter( 'wp_is_mobile', array( self::class, 'filter_wp_is_mobile' ), 999 );
	}

	/**
	 * Server-side mobile detection. Prefers WordPress's `wp_is_mobile()`
	 * which uses the same UA tokens as core (so our bucket aligns with
	 * whatever theme-side branching uses). Falls back to a tiny inline
	 * detector if wp_is_mobile() isn't loaded (e.g. the drop-in path).
	 */
	private static function is_mobile_request(): bool {
		// A tablet with a copy of its own is built as `tablet_renders_as`
		// says, whatever wp_is_mobile() would answer.
		$opts = self::cache_settings();
		if ( Cache_Devices::tablet_split( $opts ) && self::is_tablet_request() ) {
			return Cache_Devices::MOBILE === Cache_Devices::tablet_renders_as( $opts );
		}
		if ( function_exists( 'wp_is_mobile' ) ) {
			return Device_Check::own_lookup();
		}
		// Fallback for the rare context where wp_is_mobile() isn't loaded.
		// Mirrors core's wp_is_mobile() EXACTLY — including the
		// Sec-CH-UA-Mobile client hint it checks *before* UA tokens — so the
		// bucket this picks matches whatever the engine's primary path (and
		// the drop-in's own copy of this logic) would pick for the same
		// request. Drift here re-introduces the cross-path key mismatch.
		if ( isset( $_SERVER['HTTP_SEC_CH_UA_MOBILE'] ) ) {
			return '?1' === $_SERVER['HTTP_SEC_CH_UA_MOBILE'];
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return Cache_Devices::MOBILE === Cache_Devices::from_hint_or_user_agent( null, $ua );
	}

	/**
	 * Filesystem-safe directory name for a host, or '' when unusable.
	 *
	 * The charset MUST match the static tree (store_static()) and the
	 * drop-in's own copy, or the paths disagree about where an entry lives.
	 * The colon of `host:port` is stripped: it is legal in a Host header but
	 * not portable in a path.
	 *
	 * @param string $host Raw host, e.g. from HTTP_HOST.
	 * @return string Safe directory segment, or '' if nothing usable remains.
	 */
	/**
	 * The host segment of the STATIC tree — `xspeed-static/<host>/…`, which
	 * the web server resolves without PHP.
	 *
	 * Different from host_dir(): here the port is folded INTO the segment
	 * (`localhost:8080` → `localhost8080`) rather than dropped, because the
	 * generated server rules have to reproduce this from their own variables
	 * and nginx's `$host` has no port to drop — see the `$xspeed_host`
	 * derivation in nginx_snippet(). Shared by the write and the purge so the
	 * two can't drift; when they did, purging a page on a ported host deleted
	 * nothing and the stale copy kept being served by the rewrite.
	 *
	 * Lowercased, and a `:80` or `:443` suffix is dropped, because nginx's
	 * `$host` is lowercase and port-free and the purge and GC paths already
	 * name the host that way. A raw `Host: EXAMPLE.COM` or `example.com:443`
	 * otherwise wrote a copy the nginx rule never looked for and no purge
	 * ever reached. (#885)
	 */
	public static function static_host_dir( string $host ): string {
		$host = strtolower( $host );
		$host = (string) preg_replace( '/:(?:80|443)$/', '', $host );
		return (string) preg_replace( '/[^a-z0-9.\-]/', '', $host );
	}

	public static function host_dir( string $host ): string {
		$host = str_replace( "\0", '', $host );
		// Drop the port BEFORE filtering, or `example.com:8080` collapses to
		// `example.com8080` — which both loses the boundary and could collide
		// with a real host of that name.
		$colon = strpos( $host, ':' );
		if ( false !== $colon ) {
			$host = substr( $host, 0, $colon );
		}
		$host = preg_replace( '/[^a-zA-Z0-9.\-]/', '', $host );
		// Collapse any run of dots so no traversal sequence can survive the
		// charset filter (`a/../b` would otherwise reduce to `a..b`).
		$host = preg_replace( '/\.{2,}/', '.', (string) $host );
		$host = trim( (string) $host, '.-' );
		return '' === $host ? '' : $host;
	}

	/**
	 * The per-site bucket a cache entry belongs to: `<host>` on a single
	 * site, `<host>/<path-prefix>` for a subdirectory multisite blog.
	 *
	 * On multisite every blog shares one cache directory, and a flat md5
	 * filename carries no clue which site wrote it — so purging one subsite
	 * swept the whole network cold. (#6)
	 *
	 * Host alone is NOT enough: a subdirectory network (the common layout)
	 * puts every blog on the same host, so `example.com/` and
	 * `example.com/siteb/` would share a bucket and keep purging each other.
	 * The path prefix is what separates them, and it is derivable from the
	 * REQUEST_URI alone — which matters because the drop-in must compute
	 * this identical value before WordPress (and get_blog_details()) exist.
	 *
	 * Subdomain and domain-mapped networks differ by host already, so they
	 * get a bare host bucket and are unaffected.
	 *
	 * @param string $host Raw host.
	 * @param string $uri  Raw REQUEST_URI (query string is ignored).
	 * @return string Bucket path, always non-empty.
	 */
	public static function site_bucket( string $host, string $uri ): string {
		$dir = self::host_dir( $host );
		if ( '' === $dir ) {
			$dir = 'default';
		}

		$prefix = self::site_path_prefix();
		return '' === $prefix ? $dir : $dir . '/' . $prefix;
	}

	/**
	 * The current blog's path prefix as a single safe segment ('' for the
	 * root blog or a non-multisite install). `/siteb/` becomes `siteb`;
	 * a nested `/a/b/` becomes `a-b` so the bucket stays one level deep.
	 *
	 * Written to a sidecar for the drop-in by sync_site_paths().
	 */
	public static function site_path_prefix(): string {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return '';
		}
		if ( function_exists( 'is_subdomain_install' ) && is_subdomain_install() ) {
			return ''; // Hosts already differ; no prefix needed.
		}
		$path = function_exists( 'get_blog_details' ) ? (string) get_blog_details()->path : '/';
		return self::path_prefix_segment( $path );
	}

	/** @see Cache_Ops::bucket_for_url() */
	public static function bucket_for_url( string $host, string $path ): string {
		return Cache_Ops::bucket_for_url( $host, $path );
	}

	/** @see Cache_Ops::blog_for_path() */
	protected static function blog_for_path( string $host, string $path ): ?string {
		return Cache_Ops::blog_for_path( $host, $path );
	}

	/**
	 * Normalise a blog path ('/', '/siteb/', '/a/b/') into a single
	 * filesystem-safe segment. Shared with the drop-in's copy.
	 */
	public static function path_prefix_segment( string $path ): string {
		$path = trim( str_replace( "\0", '', $path ), '/' );
		if ( '' === $path ) {
			return '';
		}
		$path = preg_replace( '/[^a-zA-Z0-9._\-\/]/', '', $path );
		$path = str_replace( '/', '-', (string) $path );
		return trim( (string) $path, '.-' );
	}

	/** @see Cache_Ops::site_path_raw() */
	public static function site_path_raw(): string {
		return Cache_Ops::site_path_raw();
	}

	/** @see Cache_Ops::other_blog_static_dirs() */
	protected static function other_blog_static_dirs( string $static_root ): array {
		return Cache_Ops::other_blog_static_dirs( $static_root );
	}

	/** @see Cache_Ops::current_static_scope() */
	public static function current_static_scope(): string {
		return Cache_Ops::current_static_scope();
	}

	/**
	 * The bucket for the CURRENT request. Never empty, so an entry is never
	 * written to the tree root (which is what the unscoped sweeps used to
	 * delete indiscriminately).
	 */
	public static function current_host_dir(): string {
		$host = self::current_host();
		return self::site_bucket( $host, self::request_path( '/' ) );
	}

	/**
	 * The host the CURRENT blog is served from.
	 *
	 * Deliberately NOT just $_SERVER['HTTP_HOST']: inside a
	 * switch_to_blog() the request header still names whichever site is
	 * serving the admin screen, while the cache entries we want belong to
	 * the switched-to blog. On a subdomain network the host IS the bucket,
	 * so reading the header there would make Pro's per-site "purge this
	 * site" button clear the network admin's own cache instead — the very
	 * bug this scoping exists to fix, surviving in one topology.
	 *
	 * get_blog_details() follows the switch, so prefer it whenever we are
	 * on multisite, and fall back to the request header otherwise.
	 */
	public static function current_host(): string {
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_blog_details' ) ) {
			$details = get_blog_details();
			if ( $details && ! empty( $details->domain ) ) {
				return (string) $details->domain;
			}
		}

		if ( isset( $_SERVER['HTTP_HOST'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
		}

		/*
		 * No request header — WP-CLI, or WP-Cron driven by system cron.
		 *
		 * Returning '' here made the bucket resolve to the literal `default`
		 * while HTTP requests were writing to `<host>/`, so a scheduled purge
		 * swept an empty directory and reported success, and get_stats()
		 * reported 0 cached pages on a site with a full cache. That is the
		 * normal setup on any host running DISABLE_WP_CRON, which is most of
		 * them. Fall back to the site's own registered host. (QA D4 on #166)
		 */
		if ( function_exists( 'home_url' ) ) {
			$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( home_url( '/' ) ) : parse_url( home_url( '/' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- early-boot fallback only.
			if ( is_array( $parts ) && ! empty( $parts['host'] ) ) {
				return (string) $parts['host'];
			}
		}

		return '';
	}

	/**
	 * Ensure the current site's cache directory exists, with the silence
	 * index in both it and the shared root. Returns the directory.
	 */
	public static function ensure_host_dir(): string {
		$dir = XSPEED_CACHE_DIR . '/' . self::current_host_dir();
		if ( ! file_exists( XSPEED_CACHE_DIR ) ) {
			wp_mkdir_p( XSPEED_CACHE_DIR );
			self::write_silence( XSPEED_CACHE_DIR );
		}
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
			self::write_silence( $dir );
		}
		return $dir;
	}

	public static function cache_file_for( $key ) {
		return XSPEED_CACHE_DIR . '/' . self::current_host_dir() . '/' . $key . '.html';
	}

	/**
	 * If a precompressed Brotli sibling (`<file>.br`) exists and the client
	 * advertises `Accept-Encoding: br`, emit the Brotli response headers and
	 * return the `.br` path to stream. Returns null to fall through to the
	 * plain file. Keeps the PHP serve path in parity with the web server's
	 * static .br serving (mod_brotli / ngx_brotli rewrite).
	 *
	 * Free has no Brotli logic of its own — this only fires when an add-on
	 * (the Pro Brotli module) actually wrote the .br, so it's a safe no-op
	 * on Free-only installs.
	 *
	 * @param string $file Absolute path to the cached .html file.
	 * @return string|null The .br path to stream, or null to serve $file.
	 */
	public static function maybe_serve_brotli( string $file ): ?string {
		if ( headers_sent() ) {
			return null;
		}
		$accept = isset( $_SERVER['HTTP_ACCEPT_ENCODING'] )
			? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_ENCODING'] ) ) )
			: '';
		// Match `br` as a token (comma/space delimited), not a substring, so
		// a hypothetical "xbr" encoding can't false-positive.
		if ( ! preg_match( '/(^|[\s,])br([\s,;]|$)/', $accept ) ) {
			return null;
		}
		$br = $file . '.br';
		if ( ! is_string( $br ) || ! file_exists( $br ) || ! is_readable( $br ) ) {
			return null;
		}
		if ( ! self::brotli_sibling_is_usable( $file, $br ) ) {
			return null; // fall through to the plain .html
		}
		header( 'Content-Encoding: br' );
		header( 'Vary: Accept-Encoding', false );
		// The byte length changes for the compressed body — drop any
		// Content-Length the caller may have set so the stream isn't
		// truncated/padded. readfile() lets the SAPI set the right length.
		header_remove( 'Content-Length' );
		return $br;
	}

	/**
	 * Is a precompressed `.br` sibling safe to serve?
	 *
	 * Existence is not enough. The sibling is written with a plain
	 * file_put_contents() — no atomic rename — so a crash, a full disk, or a
	 * read that races the write leaves a TRUNCATED file behind. Serving that
	 * with `Content-Encoding: br` hands the browser a stream it cannot
	 * inflate: it renders nothing at all (document.body is null) and the
	 * navigation can hang. A 16-byte .br for a 172KB page reproduces it
	 * exactly. (#286)
	 *
	 * Brotli has no magic number, and no byte-level marker distinguishes a
	 * truncated stream from a short valid one (the ISLAST bit is bit-packed,
	 * not byte-aligned). So this checks only what CAN be known by stat:
	 *
	 *  - Not empty. A zero-byte sibling is unambiguously broken.
	 *  - Not older than the HTML. A stale sibling would serve the PREVIOUS
	 *    revision of the page under the current entry's ETag.
	 *
	 * A size-RATIO floor was tried here and removed. Brotli's ratio is
	 * unbounded on repetitive input: a ~1 MB page of table rows or a product
	 * grid — the ordinary shape of a big generated page — compresses to
	 * about 0.04%, so a 2% floor rejected a perfectly good sibling and sent
	 * visitors the uncompressed page instead, silently. Measured: 963 KB of
	 * repeated markup → 89 bytes at q5 (0.009%). No floor can separate
	 * "impossibly small" from "extremely compressible" for arbitrary HTML.
	 *
	 * Truncation is prevented at the WRITE side instead — see
	 * write_atomic(), which the Brotli writer uses so a partial file is
	 * never visible under the final name. Detection at read time cannot be
	 * made correct; not creating the bad file can.
	 *
	 * Anything suspicious returns false and the caller streams the plain
	 * .html — slower, always correct. Serving an uninflatable body is worse
	 * than serving no compression at all.
	 *
	 * @param string $file Absolute path to the .html cache file.
	 * @param string $br   Absolute path to its .br sibling.
	 * @return bool True when the sibling may be served.
	 */
	/**
	 * Write a cache sidecar so a partial file is never visible.
	 *
	 * `file_put_contents()` truncates the target and then fills it, so any
	 * reader arriving mid-write — or any crash, full disk, or killed worker
	 * — leaves a SHORT file under the real name. For HTML that degrades to a
	 * clipped page; for a `.br` sibling it is worse, because a truncated
	 * brotli stream is not a short page but an UNINFLATABLE one: the browser
	 * renders nothing at all and the navigation can hang.
	 *
	 * Writing to a unique temp file in the same directory and renaming is
	 * atomic on POSIX, so readers see either the previous complete file or
	 * the new complete file, never a partial one. This is the half of #286
	 * that is actually fixable — a read-time heuristic cannot tell a
	 * truncated brotli stream from a very small valid one, but a truncated
	 * file that never becomes visible needs no detection.
	 *
	 * @param string $path     Absolute destination path.
	 * @param string $contents Bytes to write.
	 * @return bool True when the destination now holds exactly $contents.
	 */
	public static function write_atomic( string $path, string $contents ): bool {
		$dir = dirname( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WP_Filesystem needs admin creds unavailable on a frontend cache write; this is our own cache dir.
		if ( ! is_dir( $dir ) || ! is_writable( $dir ) ) {
			return false;
		}

		// Same directory, so the rename stays on one filesystem — a rename
		// across devices is a copy and loses atomicity.
		$tmp = @tempnam( $dir, '.xspeed-tmp-' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failure returns false and the caller skips the write.
		if ( ! is_string( $tmp ) || '' === $tmp ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents -- WP_Filesystem needs admin creds unavailable on a frontend cache write; target is our own cache dir.
		$written = @file_put_contents( $tmp, $contents ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- handled by the length check below.

		// A short write is exactly the failure this function exists to
		// prevent, so verify the byte count before publishing the file.
		if ( false === $written || $written !== strlen( $contents ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort cleanup of our own temp file; non-fatal.
			return false;
		}

		// tempnam() creates the file 0600; cache files must stay readable by
		// the web server, which may run as a different user.
		function_exists( 'chmod' ) && @chmod( $tmp, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged -- the web server may run as another uid and must be able to read the published file; a chmod failure is not fatal.

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- the atomic publish this function exists for; WP_Filesystem offers no atomic rename and needs admin creds.
		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort cleanup; non-fatal.
			return false;
		}

		return true;
	}

	public static function brotli_sibling_is_usable( string $file, string $br ): bool {
		$br_size = (int) @filesize( $br ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a stat failure means "don't serve it", handled by the <= 0 check.
		if ( $br_size <= 0 ) {
			return false;
		}

		$html_size = (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
		if ( $html_size <= 0 ) {
			return false;
		}

		// A sibling older than the page it compresses is stale.
		$br_mtime   = (int) @filemtime( $br );   // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
		$html_mtime = (int) @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
		if ( $br_mtime > 0 && $html_mtime > 0 && $br_mtime < $html_mtime ) {
			return false;
		}

		// The writer recorded how many bytes it produced. Where that record
		// exists, truncation is a certainty rather than an inference: a
		// stream shorter than its own declared length cannot inflate, and
		// one that matches was published whole. This is what a size ratio
		// could never be — brotli's ratio is unbounded on repetitive input,
		// so a 0.01% sibling of a generated page is genuinely valid.
		//
		// Absent for a sibling written before this version, or by an add-on
		// that writes the file directly. That case keeps the checks above
		// and no more, which is where a pre-existing truncated file on a
		// live site still slips through — write_atomic() stops NEW ones,
		// but it cannot retroactively vouch for what is already on disk.
		$expected = self::brotli_expected_size( $br );
		if ( $expected > 0 && $br_size !== $expected ) {
			return false;
		}

		return true;
	}

	/**
	 * Path of the sidecar recording a `.br` sibling's complete byte count.
	 *
	 * Kept beside the sibling as `<file>.html.br.size` rather than folded
	 * into the entry's `.meta`: the static tree the web server serves has no
	 * `.meta` at all, and the two trees must answer this question the same
	 * way. Every path that deletes a `.br` deletes this with it.
	 *
	 * @param string $br Absolute path to the `.br` sibling.
	 * @return string Absolute path to its size sidecar.
	 */
	public static function brotli_size_sidecar( string $br ): string {
		return $br . '.size';
	}

	/**
	 * The byte count the writer recorded for a `.br` sibling, or 0 when no
	 * record exists (a sibling predating this version, or written by an
	 * add-on that bypassed write_brotli_sibling()).
	 *
	 * @param string $br Absolute path to the `.br` sibling.
	 * @return int Expected size in bytes, or 0 when unknown.
	 */
	public static function brotli_expected_size( string $br ): int {
		$sidecar = self::brotli_size_sidecar( $br );
		if ( ! is_file( $sidecar ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own cache dir; WP_Filesystem needs admin creds unavailable on a frontend HIT.
		$raw = @file_get_contents( $sidecar ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable sidecar means "unknown", handled by the cast below.
		return max( 0, (int) trim( (string) $raw ) );
	}

	/**
	 * Publish a `.br` sibling together with the record of its own length.
	 *
	 * The single writer every producer of a `.br` should route through — the
	 * Pro Brotli module included. Publishing the body atomically stops a
	 * truncated file from ever becoming visible; recording the byte count
	 * lets the serve path prove wholeness for the files that already exist
	 * on disk when this ships.
	 *
	 * Order matters: the size sidecar is removed first and written last, so
	 * a reader arriving mid-update sees "no record" (checks above still
	 * apply) rather than the previous body's length against the new body.
	 *
	 * @param string $br       Absolute path to the `.br` sibling to write.
	 * @param string $contents Compressed bytes.
	 * @return bool True when both the sibling and its size record are in place.
	 */
	public static function write_brotli_sibling( string $br, string $contents ): bool {
		$sidecar = self::brotli_size_sidecar( $br );
		if ( is_file( $sidecar ) ) {
			wp_delete_file( $sidecar );
		}

		if ( ! self::write_atomic( $br, $contents ) ) {
			return false;
		}

		if ( self::write_atomic( $sidecar, (string) strlen( $contents ) ) ) {
			return true;
		}

		// The body landed but its length did not. That sibling is servable
		// and unguarded — exactly the file this function exists to prevent —
		// and the caller has no way to know. Withdraw it: a MISS costs one
		// uncompressed response, where an unguarded sibling can cost a blank
		// page for as long as the entry lives.
		wp_delete_file( $br );
		return false;
	}

	/**
	 * Sidecar metadata file for a cache entry. Holds response bits the HIT
	 * path must replay — Content-Type (cached feeds → application/rss+xml,
	 * sitemaps → text/xml) and status (a cached 404 must serve 404, not
	 * 200). JSON, one tiny file per entry, written only when there's
	 * something non-default to replay.
	 */
	public static function cache_meta_for( $key ) {
		return XSPEED_CACHE_DIR . '/' . self::current_host_dir() . '/' . $key . '.meta';
	}

	/**
	 * Read the .meta sidecar for a cache entry as an array, or [] if none.
	 * Keys: 'content_type' (string), 'status' (int), 'ttl' (int seconds).
	 * Used on the HIT path to replay content-type/status before streaming
	 * the file, and by Cache_GC to age an entry by its own TTL rather than
	 * the global one — hence public.
	 */
	public static function read_meta( $key ): array {
		$meta_file = self::cache_meta_for( $key );
		if ( ! file_exists( $meta_file ) ) {
			return array();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own cache dir; WP_Filesystem needs admin creds unavailable on a frontend HIT.
		$raw  = file_get_contents( $meta_file );
		$data = json_decode( (string) $raw, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Conditional-GET support for a cache HIT. Emits Last-Modified + ETag
	 * derived from the cache file's mtime, and — when the request's
	 * If-Modified-Since / If-None-Match still match — sends 304 Not Modified
	 * and returns true (caller should exit without a body). Returns false to
	 * proceed with a normal 200 body. Lets aggregators/browsers skip
	 * re-downloading an unchanged cached response. (FBS-82407 #5)
	 *
	 * Also stamps `X-XSpeed-Built` from the same mtime. This is the PHP serve
	 * path's build time, and the only place on it that holds the file: mark()
	 * has already run by the time we get here and resolved the edge-header
	 * filter without one. Both are emitted, and a purge verifier prefers the
	 * stamp: `Last-Modified` carries the same integer, but it is a generic
	 * header that the origin-side cache layer such a verifier exists to
	 * detect — or any proxy in between — may rewrite to its own store time,
	 * which would turn a stale origin into a pass. Nothing but xSpeed's own
	 * serve code writes `X-XSpeed-Built`, so a value older than the purge is
	 * proof the origin answered with old HTML.
	 *
	 * @param string   $file  Absolute path to the cache .html file.
	 * @param int|null $mtime The entry's mtime when the caller holds it open.
	 *                        A listener in mark() may have purged the file by
	 *                        now, and filemtime() would warn. (#887)
	 * @return bool True when a 304 was sent.
	 */
	public static function serve_not_modified( string $file, ?int $mtime = null ): bool {
		$mtime = $mtime ?? (int) filemtime( $file );
		if ( $mtime <= 0 ) {
			return false;
		}
		$last_modified = gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT';
		$etag          = '"' . md5( $file . '|' . $mtime ) . '"';
		header( 'Last-Modified: ' . $last_modified );
		header( 'ETag: ' . $etag );
		// Before the 304 branch below, so a conditional request that gets a
		// bodyless 304 still carries the stamp. A verifier's fetch may well
		// be conditional, and a 304 with no build time reads as unverifiable.
		header( self::BUILT_HEADER . ': ' . $mtime );

		$ims = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) ) : '';
		$inm = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) ) : '';

		$etag_match = '' !== $inm && false !== strpos( $inm, $etag );
		// RFC 9110 §13.1.3: with If-None-Match sent, the date is ignored.
		// Every cart copy of a page has its own ETag, and a browser
		// revalidating the plain copy it kept must not get a 304 for a
		// shopper's copy because that copy is older. Only while cart copies
		// exist, so a site without them answers exactly as before. (#649)
		$date_counts = '' === $inm || ! Cart_Vary::enabled();
		$time_match  = $date_counts && '' !== $ims && ( strtotime( $ims ) >= $mtime );

		if ( $etag_match || $time_match ) {
			// The caller exits without a body on true. If the 304 could not
			// be sent, that would leave an empty 200, which a CDN stores as
			// the page. Serving the full body instead costs bandwidth only.
			return self::send_status( 304 );
		}
		return false;
	}

	/**
	 * Set the response status on the PHP serve path, and report whether it
	 * was sent.
	 *
	 * By template_redirect WordPress has already sent its own status line:
	 * WP::handle_404() calls status_header(), which uses
	 * `header( 'HTTP/1.1 200 OK', true, 200 )`. On PHP-FPM and CGI a bare
	 * http_response_code() cannot replace that line. The client still gets
	 * 200, PHP 8.5 logs "Calling http_response_code() after header('HTTP/...')
	 * has no effect", and the getter reports the new code anyway, so nothing
	 * downstream notices. A 304 sent that way went out as a 200 with an empty
	 * body, and Cloudflare cached it. (#350, #286)
	 *
	 * A full status line with the code replaces WordPress's line, the same
	 * way status_header() does. It is built here rather than through
	 * status_header() because that function returns without sending anything
	 * for a code it has no reason phrase for.
	 *
	 * @param int $code HTTP status code.
	 * @return bool False when nothing was sent: headers already out, or not a status code.
	 */
	public static function send_status( int $code ): bool {
		if ( $code < 100 || $code > 599 || headers_sent() ) {
			return false;
		}
		$protocol = function_exists( 'wp_get_server_protocol' ) ? wp_get_server_protocol() : 'HTTP/1.1';
		$reason   = function_exists( 'get_status_header_desc' ) ? (string) get_status_header_desc( $code ) : '';
		header( rtrim( $protocol . ' ' . $code . ' ' . $reason ), true, $code );
		return true;
	}

	public static function is_expired( $file ) {
		// cache_expiry now owned by CacheModule; per-post override
		// (Phase 3.4) shrinks the TTL further when the editor set one.
		$opts            = Settings_Manager::get( 'cache' );
		$max_age         = (int) $opts['cache_expiry'] * HOUR_IN_SECONDS;
		$post_override   = Cache_Rules::expiry_override_seconds_for_post( Cache_Rules::current_post_id() );
		if ( null !== $post_override ) {
			$max_age = $post_override;
		}

		/**
		 * Filter the max-age (seconds) for the current cache entry.
		 *
		 * Lets an add-on apply a request-type-specific TTL — e.g. the
		 * xspeed-pro feed cache gives feeds a longer expiry than pages,
		 * since aggregators tolerate more staleness. Return seconds.
		 *
		 * @param int $max_age Computed max-age in seconds.
		 */
		$max_age = (int) apply_filters( 'xspeed_cache_max_age', $max_age );

		// Honour the per-entry TTL the .meta sidecar carries, when it is
		// SHORTER than what we just resolved. The sidecar records the TTL
		// this specific entry was written under — a nonce cap (#236), a Pro
		// feed/404 expiry — and the drop-in already reads it. is_expired()
		// did not, so on the engine path a capped entry was still served for
		// the full configured lifetime: exactly the stale nonce the cap
		// exists to prevent. Only ever shortens, so an entry can never be
		// kept alive past the configured maximum by a stale sidecar.
		// Derive the sidecar from the FILE we were handed rather than
		// recomputing cache_key(): callers legitimately ask about an entry
		// that isn't the current request's (Cache_GC sweeps, Pro's warmer),
		// and cache_key() would answer for the wrong one — besides needing a
		// request context this function has no business requiring.
		$meta_file = preg_replace( '/\.html$/', '.meta', (string) $file );
		if ( is_string( $meta_file ) && $meta_file !== $file && is_readable( $meta_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own cache dir; WP_Filesystem needs admin creds unavailable on a frontend read.
			$raw     = file_get_contents( $meta_file );
			$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( is_array( $decoded ) && isset( $decoded['ttl'] ) ) {
				$entry_ttl = (int) $decoded['ttl'];
				if ( $entry_ttl > 0 && ( $max_age < 1 || $entry_ttl < $max_age ) ) {
					$max_age = $entry_ttl;
				}
			}
		}

		// A missing file is "expired" — the caller should re-render. Guard
		// filemtime() rather than letting it warn: callers legitimately ask
		// about a file that isn't there (Pro's predictive warmer probes for
		// freshness, and Cache_GC can collect an entry between the check and
		// the read), and on a site with WP_DEBUG the warning is noise.
		$mtime = file_exists( $file ) ? filemtime( $file ) : false;
		if ( false === $mtime ) {
			return true;
		}

		return ( time() - (int) $mtime ) > $max_age;
	}

	/**
	 * Accumulator for the full response body across all output-handler phases.
	 *
	 * PHP invokes an ob_start() callback once per flush, and each invocation
	 * only receives the chunk produced *since the previous flush*. If anything
	 * during the render calls `ob_flush()` or `flush()` (some themes, lazy-
	 * load plugins, AMP, etc. do), the final-phase call would otherwise only
	 * see the tail of the page — and we'd cache a truncated response that
	 * gets served repeatedly until purge. We accumulate every chunk here so
	 * the cache file always reflects the complete page.
	 *
	 * @var string
	 */
	private static $accumulated = '';

	/**
	 * Minify the page, or keep it when minifying lost it.
	 *
	 * The floor the rendered page already passes (#723), applied again after
	 * the minifier: both write paths minify after that check, so a minifier
	 * that returned '' or a stub (#1090) had its result signed and stored.
	 *
	 * @param string $html The page about to be signed and stored.
	 * @return string
	 */
	private static function minified_or_original( string $html ): string {
		$minified = Minifier::minify_html( $html );
		if ( ! is_string( $minified ) || strlen( trim( $minified ) ) < 255 ) {
			return $html;
		}
		return $minified;
	}

	public static function finalize_buffer( $buffer, $phase = PHP_OUTPUT_HANDLER_FINAL ) {
		self::$accumulated .= $buffer;

		// On non-final phases (mid-request flushes), pass the current chunk
		// through to the client unmodified and keep collecting. The WP 6.9
		// filter path always passes the full body in one shot with the
		// default $phase, so it falls straight through to the final block.
		$is_final = ( $phase & ( PHP_OUTPUT_HANDLER_FINAL | PHP_OUTPUT_HANDLER_END ) ) !== 0;
		if ( ! $is_final ) {
			return $buffer;
		}

		$full              = self::$accumulated;
		self::$accumulated = '';

		// Consumed here, on every final path, so a later call can never
		// compare against this request's snapshot.
		$asset_stamp               = self::$asset_stamp_at_open;
		self::$asset_stamp_at_open = null;
		$defer_write               = self::$defer_write;
		self::$defer_write         = false;

		if ( strlen( $full ) < 255 ) {
			return $buffer;
		}

		// Status gate. We cache 200 by default. A 404 may be cached too,
		// but only when an add-on (xspeed-pro 404 cache) opts in for a
		// genuine is_404() — never a transient 404 (maintenance screen,
		// DB error, or a 404 emitted outside the main query), which would
		// otherwise be frozen until purge. Any other status is skipped.
		$status = function_exists( 'http_response_code' ) ? (int) http_response_code() : 200;
		if ( 200 !== $status ) {
			if ( 404 !== $status || ! self::should_cache_404() ) {
				return $buffer;
			}
		}

		// A body that is not HTML must not be stored under the page key, and
		// must not go through the HTML transforms either. Plugins negotiate
		// other representations on the same URL (SEOPress Pro answers
		// `Accept: text/markdown` with Markdown); cache_key() cannot tell the
		// variants apart, so whichever arrived first after a purge was replayed
		// to every visitor. Pass it through untouched. (#693)
		if ( self::markdown_variant_request() ) {
			return self::store_markdown_variant( $buffer, $full, $status, $asset_stamp );
		}
		if ( self::content_type_blocks_write( self::response_content_type() ) ) {
			return $buffer;
		}

		// If no mid-request flush happened, $buffer === $full and we can
		// safely minify the on-wire bytes too. Otherwise earlier chunks have
		// already been sent unminified, so we minify only what goes to disk —
		// the first visitor sees unminified HTML, every cache hit after that
		// is minified.
		$single_chunk = ( $buffer === $full );

		/**
		 * Filter: xspeed_cache_final_html
		 *
		 * Last chance to transform the fully-rendered page HTML before it is
		 * minified and written to the cache file. Runs on cache MISS only, so
		 * whatever a listener injects here is baked into the cached HTML and
		 * replayed on every subsequent HIT (the drop-in short-circuits before
		 * PHP on a HIT — a wp_head hook would never fire there).
		 *
		 * The Preload module uses this to inject the LCP-image <link rel=preload>
		 * + preconnect hints and add fetchpriority="high" to the hero <img>.
		 * Keep listeners fast and idempotent; this is the on-wire body.
		 *
		 * A result with fewer than 255 non-whitespace bytes is treated as a
		 * failed listener and replaced by the rendered page.
		 *
		 * @param string $full Complete page HTML.
		 */
		$rendered = $full;
		$full     = apply_filters( 'xspeed_cache_final_html', $full );

		// A listener whose preg_* call fails returns null, which a cast turns
		// into ''. That empty string used to be signed, sent and cached, and
		// nginx then served the signature comment as a HIT to every visitor
		// until purge. Same floor as the rendered page above. (#723)
		if ( ! is_string( $full ) || strlen( trim( $full ) ) < 255 ) {
			$full = $rendered;
		}
		if ( $single_chunk ) {
			$buffer = $full;
		}

		// minify_html now owned by the Minify module; read through the
		// module's storage so this stays consistent with the engine that
		// applies CSS/JS minification.
		$minify_opts = Settings_Manager::get( 'minify' );
		if ( ! empty( $minify_opts['minify_html'] ) ) {
			$full = self::minified_or_original( $full );
			if ( $single_chunk ) {
				$buffer = $full;
			}
		}

		// AFTER minification on purpose — the HTML minifier strips comments,
		// so signing earlier would erase the signature from every minified
		// page. Baked into the cached bytes so all three serve paths (nginx
		// static rewrite, .htaccess, the PHP drop-in) carry it identically.
		$full = self::signed( $full );
		if ( $single_chunk ) {
			$buffer = $full;
		}

		// Per-site directory — see ensure_host_dir(). (#6)
		self::ensure_host_dir();

		// Path safety: cache_file_for() builds
		// `XSPEED_CACHE_DIR . '/' . <host> . '/' . $key . '.html'` where $key
		// is an md5() — 32 lowercase hex chars — optionally followed by
		// `.c<cart hash>`, which Cart_Vary only accepts as 32 more — and <host> is filtered by host_dir() to [A-Za-z0-9.-] with leading
		// dots trimmed, so no traversal sequence ('..', '/', null byte, etc.)
		// can appear in either segment. The write is therefore always inside
		// XSPEED_CACHE_DIR.
		$key = self::cache_key();

		// Query-string gate. should_cache() waved this request through
		// because every param is on the ignored_query_params allow-list, and
		// cache_key() drops the query so reads share the canonical entry.
		// That sharing is safe on READ but not on WRITE: this response was
		// rendered WITH the params, and WordPress reflects REQUEST_URI into
		// form actions, share links and plugin smart tags — so storing it
		// would serve an attacker-chosen variant under the clean URL for the
		// whole TTL (#241).
		//
		// This sits BELOW the transforms deliberately. Returning above them
		// also skipped xspeed_cache_final_html, and every listener disables
		// its own fallback ob_start() when the page cache is on precisely
		// because that filter is the shared transport — so a visitor
		// arriving on ?utm_source=… was served HTML with no LCP preload, no
		// preconnect, no CDN rewrite, no CSS combine and no HTML minify.
		// That is the ad-click and newsletter cohort getting the least
		// optimised page on the site. Only the WRITE is skipped, which is
		// what this fix was always meant to do — and it is where the
		// deferred writer has always placed its own copy of the guard.
		if ( self::query_string_blocks_write() ) {
			return $buffer;
		}

		// should_cache() read DONOTCACHEPAGE when the buffer opened, on
		// template_redirect priority 0. A plugin that defines it later in the
		// request (SEOPress does, at priority 10) was never seen. (#693)
		if ( self::donotcachepage_blocks_write() ) {
			return $buffer;
		}

		// A purge deleted minified or combined files while this page was
		// rendering, so it may link names that are gone. Serve it, but do
		// not store it; the next request renders against the files as they
		// are now.
		if ( self::assets_purged_since( $asset_stamp ) ) {
			return $buffer;
		}

		// A shopper's cart copy is stored only when the cart WooCommerce
		// loaded has the hash in the cookie, so a copied hash cannot put
		// another cart's page in front of real shoppers. (#649)
		if ( ! Cart_Vary::may_store( $key, $full ) ) {
			return $buffer;
		}

		// The optimized version of this URL is seconds away (#856), so storing
		// this render would serve it to every visitor until the build purges
		// it. Asked last, after every other gate, so a held render is one that
		// would really have been written. A shared 404 entry has no URL to
		// build for.
		if ( 200 === $status ) {
			$hold_host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : 'default';
			if ( Cache_Write_Hold::should_hold( $hold_host, self::request_path( '/' ) ) ) {
				Cache_Write_Hold::send_headers();
				return $buffer;
			}
		}

		$file = self::cache_file_for( $key );

		// A render-time translation plugin (TranslatePress) wraps our buffer,
		// so the bytes we hold here are still UNTRANSLATED — its callback has
		// not run yet, and writing now would cache English under a French URL
		// and bake in its internal #TRPLINKPROCESSED markers. Hand off to
		// shutdown, where the outer buffer has already translated, and let
		// the pass-through below deliver this request untouched.
		//
		// Any other plugin's buffer between the capture buffer and ours is
		// the same case: ShortPixel's WebP <picture> tags reached the MISS
		// visitor and never the stored copy. (#768)
		if ( $defer_write || self::translation_plugin_active() ) {
			self::$deferred_key           = $key;
			self::$deferred_asset_stamp   = $asset_stamp;
			self::$deferred_sent_finished = $single_chunk;
			// Reaching here means finalize_buffer() ran to completion: the
			// status gate passed, should_cache() said yes, and PHP handed us
			// the whole buffer. A wp_die() or exit() mid-render unwinds the
			// buffer stack WITHOUT calling this callback, so the flag stays
			// false and the shutdown writer declines — see the guard there.
			self::$render_completed = true;
			// A PHP shutdown function, not a WP `shutdown` action: this must
			// run after the output-buffer stack has unwound, and WP's
			// shutdown action fires while our outer buffer is still open.
			register_shutdown_function( array( __CLASS__, 'write_deferred_translated_cache' ) );
			return $buffer;
		}

		$stored = self::publish_page( $file, $full, $asset_stamp );
		// An assets purge opened while this page rendered: serve it, store nothing.
		if ( 0 === $stored ) {
			return $buffer;
		}

		/*
		 * No edge headers on a MISS. Not even a stored one.
		 *
		 * A MISS is the FIRST render, and it is the render most likely to be
		 * replaced: critical CSS and unused CSS are generated after the fact
		 * and applied to later requests, so the copy written here is the
		 * pre-optimization one. Telling a CDN to hold it pins exactly the
		 * version xSpeed is about to improve on — reported from a live site,
		 * where Cloudflare had cached an unoptimized first render.
		 *
		 * `CDN-Cache-Control` is why it reaches the edge at all: Cloudflare
		 * honours it as the CDN-targeted directive whatever its own cache
		 * rules say, so an origin header is enough to pin HTML for the whole
		 * TTL even where edge page caching is switched off.
		 *
		 * A HIT is the safe moment and the honest one: it means xSpeed is
		 * serving its stored copy, that copy is what the edge would mirror,
		 * and a later regeneration purges it — which reaches the edge through
		 * the purge actions. So the edge caches from the second visitor on,
		 * one render later than before and the right one.
		 */

		/**
		 * Fires after the flat hash cache file ({md5}.html) is written.
		 *
		 * Mirror of `xspeed_static_file_written` for the flat cache. The PHP
		 * serve path (Cache::maybe_serve_brotli / the drop-in) serves THIS
		 * file and looks for a `{md5}.html.br` sibling — which only the Pro
		 * Brotli listener on this hook writes. Without it the .br sibling was
		 * never created and the PHP path could never serve Brotli (FBS-83039,
		 * Blocker 2): the static-tree .br (written on xspeed_static_file_written)
		 * lives in a different cache layout the PHP path never reads.
		 *
		 * @param string $file Absolute path to the flat cache file just written.
		 * @param string $full The HTML written to it.
		 */
		do_action( 'xspeed_flat_file_written', $file, $full );

		// Persist a non-default Content-Type so the HIT path can replay it
		// (cached feeds must serve application/rss+xml, not text/html).
		// Only written when the response set a content-type other than
		// the HTML default — pages don't pay for an extra file.
		self::write_meta( $key, $full );
		self::prune_cart_copies( $key );

		// Static-cache tree (xspeed-static/{host}{path}/index.html). The
		// .htaccess rewrite block serves this file directly via the web
		// server, bypassing PHP for ~3-5× lower TTFB vs the drop-in path.
		// store_static() returns silently on any path/permission issue —
		// the drop-in remains the safety net.
		//
		// Skip it entirely when mobile_separate is on: the rewrite is
		// disabled in that mode (static_rewrite_allowed()), so a static file
		// would only be dead weight — and a device-blind one at that.
		// Skip the static-tree write for responses the web server can't replay
		// correctly: a non-200 status (a cached 404 would be served as a soft
		// 200, FBS-82406) or a non-HTML content-type (a cached feed would go
		// out as text/html, FBS-82407). The web server serves these .html files
		// directly with no PHP, so there's no .meta replay — keep them on the
		// drop-in / PHP path instead, which DOES replay status + content-type.
		// The static tree cannot replay a sidecar. A file served straight by
		// the web server carries the headers baked into the rule that serves
		// the whole site — the very answer this entry exists because it
		// disagreed with. Same reasoning as the status and content-type
		// cases: what the fast path cannot replay belongs on the drop-in path.
		if ( self::static_rewrite_allowed()
			&& self::response_is_plain_html()
			&& array() === self::per_entry_edge_headers() ) {
			self::store_static( $full, $asset_stamp );
		}

		return $buffer;
	}

	/**
	 * Write the current response to the static-cache tree at
	 * `xspeed-static/{host}{request_uri}/index.html`. The web-server
	 * rewrite block points at this path so cache hits skip PHP
	 * entirely. Caller already minified/finalized $html.
	 *
	 * Path safety: $host is restricted to a `[a-zA-Z0-9.\-]` allowlist;
	 * the path goes through static_path(), which decodes it the way the
	 * web server will and refuses anything that could leave the host
	 * directory or share a file with another page. After the directory is
	 * created we verify its real path is inside XSPEED_CACHE_STATIC_DIR
	 * before any write. Anything off the happy path returns silently.
	 *
	 * INVARIANT — the static tree is keyed by `{host}{path}` and NOTHING
	 * else, and both generated rewrites refuse any request that carries a
	 * query string at all (`RewriteCond %{QUERY_STRING} ^$` on Apache,
	 * `if ($args)` in nginx_snippet()). So a response may only be stored
	 * here when cache_key() adds no discriminator beyond `{host}{path}`:
	 * a query-keyed entry can never be *served* from here, only mis-served
	 * as the bare path. Any future opt-in that folds a query param into the
	 * key needs a guard below, exactly like the search one.
	 */
	/**
	 * Transient holding the most recent static-tree refusal.
	 *
	 * Short-lived on purpose: it describes what the last cacheable render
	 * actually did, so a stale entry would keep warning about a page whose
	 * nonces have since been removed. A site that still refuses simply
	 * rewrites it on the next render. (#372)
	 */
	protected const STATIC_SKIP_TRANSIENT = 'xspeed_static_skip';

	/**
	 * File beside a static index.html that holds its nonce deadline. GC reads
	 * it; every path that deletes the page must delete it too, or the folder
	 * can never be removed.
	 */
	public const EXPIRES_MARKER = '.xspeed-expires';

	/**
	 * Remember why a page was kept out of the static tree, for Health.
	 *
	 * Records the URL, the reason, and — for the nonce case — the distinct
	 * nonce KEYS found, which is what makes the finding actionable: the names
	 * (`eael_login_nonce`, `post_grid_pagination_nonce`, …) trace straight back
	 * to the plugin emitting them, and it is usually a widget the site does not
	 * use on that page. Only key names are kept, never the nonce values.
	 *
	 * @param string $reason Machine-readable refusal reason.
	 * @param string $html   The response, for extracting the nonce keys.
	 */
	private static function note_static_skip( string $reason, string $html = '' ): void {
		if ( ! function_exists( 'set_transient' ) ) {
			return;
		}

		$keys = array();
		if ( 'nonce' === $reason && '' !== $html ) {
			// Must recognise the SAME shapes response_has_nonce() refuses on,
			// or a page is skipped and reported with no keys at all — which is
			// most of them, since the plain `name="_wpnonce"` form field is the
			// commonest shape by far and only the JSON one was handled here.
			// The keys are the actionable half of the message, so a mismatch
			// leaves the admin with bad news and nothing to act on.
			//
			// Both alternations capture the KEY only: each value pattern sits
			// outside the capture group, so a nonce secret can never be stored.
			$found = array();
			if ( preg_match_all( '/name=["\']([a-z0-9_\-\[\]]*nonce[a-z0-9_\-\[\]]*)["\']/i', $html, $m ) ) {
				$found = array_merge( $found, $m[1] );
			}
			if ( preg_match_all( '/["\']([a-z0-9_\-]*nonce[a-z0-9_\-]*)["\']\s*:\s*["\'][a-f0-9]{8,}["\']/i', $html, $m ) ) {
				$found = array_merge( $found, $m[1] );
			}
			// The query-arg shape (`?_wpnonce=…`) has no key name to report
			// beyond the literal, so name it explicitly rather than reporting
			// nothing for a page that was genuinely refused.
			if ( preg_match( '/(?:[?&]|&#0*38;|&amp;)_wpnonce=/i', $html ) ) {
				$found[] = '_wpnonce';
			}
			$keys = array_slice( array_values( array_unique( $found ) ), 0, 10 );
		}

		set_transient(
			self::STATIC_SKIP_TRANSIENT,
			array(
				'reason' => $reason,
				'url'    => esc_url_raw( self::request_path() ),
				'keys'   => $keys,
				'at'     => time(),
			),
			HOUR_IN_SECONDS
		);
	}

	/** @see Cache_Ops::last_static_skip() */
	public static function last_static_skip(): array {
		return Cache_Ops::last_static_skip();
	}

	private static function store_static( string $html, ?string $asset_stamp = null ): void {
		if ( self::request_wants_json() ) {
			return;
		}
		// Search results are keyed by term in cache_key() (`|s=<term>`) but
		// carry the *path* of whatever URL was searched from — for the usual
		// `/?s=<term>` that path is `/`. Writing them here would file the
		// results page as `{host}/index.html` and the web server would serve
		// it to every visitor as the homepage: an unauthenticated visitor
		// poisons the front page with one request. Searches stay on the
		// drop-in, which replays the term-keyed entry correctly. (#191)
		//
		// This is a superset of the query-string check the exclusion gate
		// does: it also covers `/?%73=<term>`, which decodes to the same
		// search (the shape #109 fixed on the gate side).
		if ( self::should_cache_search() ) {
			return;
		}

		// Same hazard for the allow-listed query params: store_static()
		// strips the query and files the response under the bare path, which
		// the web server then serves to every visitor of the clean URL with
		// no PHP involved at all — so none of the engine's checks can catch
		// it later (#241). The callers already gate on this, but the guard
		// is repeated here because this tree is the most dangerous of the
		// three write sites and must not depend on its callers.
		if ( self::request_has_query_string() ) {
			return;
		}

		// A shopper's cart copy. The web server serves this tree by path to
		// every visitor, so one cart's mini-cart written here would be
		// everybody's. Cart copies stay on the drop-in, which picks the copy
		// by cookie. (#649)
		if ( '' !== (string) Cart_Vary::request_suffix() ) {
			return;
		}

		// A nonce-bearing page is served here with NO PHP: no TTL check and
		// no .meta replay, so the per-entry cap that keeps the drop-in honest
		// (#236) cannot reach a file once it is written. Only Cache_GC removes
		// it, and until it does the page hands every visitor the same nonce —
		// which, once that nonce dies, breaks every anonymous form on it.
		//
		// Refusing outright was the safe answer, and it cost every
		// nonce-bearing page the static tree entirely: a site whose homepage
		// carries one unused login nonce ran PHP on every request forever.
		// The nonce's own remaining life is the better gate — the page is
		// written and its deadline recorded below for GC to enforce.
		//
		// A nonce we cannot put a clock on is still refused, and that refusal
		// is still recorded: it stays completely silent otherwise, because the
		// drop-in answers HIT while Health reports the fast path active from a
		// probe that writes its OWN file and never proves real pages reach the
		// tree. (#372)
		$nonce_ttl = self::response_has_nonce( $html ) ? self::nonce_capped_ttl( $html, 0 ) : 0;
		if ( self::response_has_nonce( $html ) && $nonce_ttl < 1 ) {
			self::note_static_skip( 'nonce', $html );
			return;
		}

		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$host = self::static_host_dir( $host );
		$uri  = self::request_path();
		if ( '' === $host || '' === $uri ) {
			return;
		}
		// Decoded the way the web server will decode it, or refused.
		$rel = self::static_path( $uri );
		if ( null === $rel ) {
			return;
		}

		$base = rtrim( XSPEED_CACHE_STATIC_DIR, '/' );
		$dir  = $base . '/' . $host . $rel;
		$file = $dir . '/index.html';

		// Resolve the parent against the cache root to be sure the
		// final path is inside our tree even if the OS does anything
		// funny with multi-byte sequences.
		$base_real = realpath( WP_CONTENT_DIR );
		if ( false === $base_real || 0 !== strpos( $base, $base_real ) ) {
			return;
		}

		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		// static_path() already refuses every traversal spelling. This
		// catches a directory in the tree that resolves somewhere else.
		$dir_real    = realpath( $dir );
		$static_real = realpath( $base );
		if ( false === $dir_real || false === $static_real || 0 !== strpos( $dir_real . '/', $static_real . '/' ) ) {
			return;
		}
		$written = self::publish_page( $file, $html, $asset_stamp );
		if ( 0 === $written ) {
			return;
		}

		// A nonce-bearing page expires on the nonce's schedule, not the site's.
		// Nothing reads this file at serve time — the web server hands over
		// index.html without PHP — so the deadline is recorded beside it for
		// GC, which is the only thing that can enforce it. Written before the
		// action below so a listener that shells out cannot race the sweep.
		if ( false !== $written && $nonce_ttl > 0 ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents -- same rationale as the write above.
			file_put_contents( $dir . '/' . self::EXPIRES_MARKER, (string) ( time() + $nonce_ttl ), LOCK_EX );
		}

		if ( false !== $written ) {
			/**
			 * Fires after a static cache file (index.html) is written.
			 *
			 * The extension point for serving pre-compressed siblings:
			 * the xspeed-pro Brotli module writes `index.html.br` next to
			 * the file here so the web server's static rewrite can serve a
			 * Brotli copy to clients that advertise `Accept-Encoding: br`,
			 * falling back to GZIP / the plain file otherwise. No core
			 * behavior depends on a listener being present.
			 *
			 * @param string $file Absolute path to the static cache file just written.
			 * @param string $html The HTML written to it.
			 */
			do_action( 'xspeed_static_file_written', $file, $html );
		}
	}

	/**
	 * Write the .meta sidecar for a cache entry when the response carries
	 * anything the HIT path must replay beyond a plain 200 text/html:
	 *   - a non-HTML Content-Type (cached feeds → application/rss+xml,
	 *     sitemaps → text/xml, …), and/or
	 *   - a non-200 status (a cached 404 must serve 404, not 200).
	 *
	 * Ordinary 200 text/html pages get NO .meta file, so the common path
	 * stays a single write.
	 *
	 * @param string $key Cache key for the current request.
	 */
	/**
	 * True only for a plain 200 text/html response — the only kind the
	 * web-server static tree can serve correctly (it streams the .html with
	 * no PHP, so it can't replay a 404 status or a feed Content-Type). Used
	 * to gate store_static() so cached 404s / feeds stay on the replay-capable
	 * drop-in / PHP path. (FBS-82406, FBS-82407)
	 */
	private static function response_is_plain_html(): bool {
		$status = function_exists( 'http_response_code' ) ? (int) http_response_code() : 200;
		if ( 200 !== $status && $status > 0 ) {
			return false;
		}
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				$ct = trim( substr( $header, strlen( 'content-type:' ) ) );
				if ( '' !== $ct && false === stripos( $ct, 'text/html' ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Append the cache signature comment to a finished page.
	 *
	 * The plugin's one outward version signal: external scanners (the
	 * xspeedcache.com speed test among them) read it to detect xSpeed and
	 * its version on a cached page, the way other cache plugins sign their
	 * output. Callers apply it AFTER HTML minification — the minifier strips
	 * comments — and before every cache write, so all serve paths carry the
	 * same bytes.
	 *
	 * The generation time is baked in here, at write time, in UTC. It is the
	 * moment the cached bytes were produced — NOT the moment they were served
	 * — because all three serve paths replay the same stored file, and two of
	 * them (the nginx/`.htaccess` static rewrite) run no PHP at all and so
	 * could never stamp a serve-time value. Reading the age of a page is the
	 * point: `generated` plus the current clock tells you how stale it is.
	 * `gmdate()` (not `current_time()`) keeps the value comparable across
	 * sites regardless of the configured timezone.
	 *
	 * @param string $html Finished page HTML.
	 * @return string HTML with the signature appended (or unchanged when a
	 *                filter removed it).
	 */
	private static function signed( string $html ): string {
		$version   = defined( 'XSPEED_VERSION' ) ? XSPEED_VERSION : '';
		$generated = gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		// The literal ' | xspeedcache.com' must survive intact, and what
		// precedes it is where an edition suffix lands: Pro appends itself by
		// str_replace()-ing on that exact token
		// (Pro_Plugin::sign_cache_signature). So the stamp goes AFTER it —
		// placed before, it sits between the version and the anchor and
		// composes as "generated <date> + Pro v1.1.3".
		$signature = sprintf(
			'<!-- Page cached by xSpeed Cache v%s | xspeedcache.com | generated %s -->',
			$version,
			$generated
		);

		/**
		 * Filter: xspeed_cache_signature
		 *
		 * The HTML comment appended to every cached page. Add-ons append
		 * their own edition/version here; white-label setups return '' to
		 * remove the comment entirely. Must remain a valid HTML comment (or
		 * an empty string) — it ships inside the cached body.
		 *
		 * @param string $signature The signature comment.
		 * @param string $version   The plugin version baked into it.
		 * @param string $generated The write-time timestamp baked into it,
		 *                          formatted `Y-m-d H:i:s UTC`.
		 */
		$signature = (string) apply_filters( 'xspeed_cache_signature', $signature, $version, $generated );
		if ( '' === trim( $signature ) ) {
			return $html;
		}
		return $html . "\n" . $signature;
	}

	/**
	 * Does this response carry a WordPress nonce?
	 *
	 * Anonymous nonces depend only on the tick (user 0, empty session
	 * token), so they are identical for every visitor — which is exactly why
	 * they cache "successfully" and then fail silently once the tick moves.
	 *
	 * Matches any form field whose NAME contains "nonce" — `_wpnonce`,
	 * `_wpnonce_<action>`, Tutor's `_tutor_nonce`, CF7's `_wpcf7_nonce` and
	 * WooCommerce's `woocommerce-add-to-cart-nonce` (which does NOT start
	 * with an underscore, so a `_`-anchored pattern misses it) — plus the
	 * `_wpnonce=` form used in nonce-bearing URLs. Deliberately keyed on
	 * `name=` so prose, CSS classes and data attributes don't false-positive.
	 *
	 * @param string $html Rendered response body.
	 */
	public static function response_has_nonce( string $html ): bool {
		if ( '' === $html ) {
			return false;
		}

		/*
		 * Three shapes, because a nonce reaches the page in three ways:
		 *
		 * 1. A form field name — `_wpnonce`, `woocommerce-login-nonce`, and
		 *    the GROUPED names form builders emit (`data[_wpnonce]`,
		 *    `frm[nonce]`). The character class deliberately allows `[` and
		 *    `]` so grouping does not hide the field: form builders are
		 *    exactly the kind of plugin #236 is about, and a missed page
		 *    keeps the old broken behaviour silently.
		 * 2. A query argument (`?_wpnonce=`) on a link, including the
		 *    `&#038;_wpnonce=` and `&amp;_wpnonce=` that esc_url() prints,
		 *    such as WooCommerce's mini-cart remove link. (#895)
		 * 3. A nonce handed to the page's own scripts rather than placed in
		 *    a visible form — `wp_localize_script()` output and inline JSON
		 *    both land as a `"nonce":"…"`-shaped pair.
		 */
		return 1 === preg_match(
			'/(name=["\'][a-z0-9_\-\[\]]*nonce[a-z0-9_\-\[\]]*["\']'
				. '|(?:[?&]|&#0*38;|&amp;)_wpnonce='
				. '|["\'][a-z0-9_\-]*nonce[a-z0-9_\-]*["\']\s*:\s*["\'][a-f0-9]{8,}["\'])/i',
			$html
		);
	}

	/**
	 * The TTL (seconds) a response may be cached for, capped to the nonce
	 * lifetime when it carries one.
	 *
	 * WordPress nonces are valid for at most `nonce_life` — 24h by default —
	 * because wp_verify_nonce() accepts the current tick and the previous
	 * one. Our own lifetime maximum is 720h and the shipped Aggressive
	 * preset is 168h, so on any site configured above 24h every anonymous
	 * front-end form carried a DEAD nonce for the majority of the cache's
	 * life and every submission was rejected — with the other plugin's error
	 * string ("Nonce not matched"), so the report never reached us (#236).
	 *
	 * `nonce_life` is the MAXIMUM a nonce can live, not the minimum, so it
	 * is the wrong number to cap with. wp_nonce_tick() buckets time into
	 * `nonce_life / 2` slices; a nonce minted x seconds into its bucket is
	 * valid for `nonce_life - x`, where x can be as large as a full bucket.
	 * Capping the entry at `nonce_life` therefore still served a dead nonce
	 * for up to half of every entry's life — 0-12h of each 24h entry,
	 * averaging 6h, re-rolled by every purge so it reads as intermittent.
	 * Capping at the guaranteed-valid remainder closes the window at every
	 * tick phase, at the cost of caching nonce-bearing pages for 12h rather
	 * than 24h.
	 *
	 * Capping is per-entry, so only nonce-bearing pages pay for it; the rest
	 * of the site keeps the configured lifetime.
	 *
	 * @param string $html    Rendered response body.
	 * @param int    $ttl     Otherwise-resolved TTL in seconds.
	 * @return int            TTL to actually use.
	 */
	/**
	 * The nonce lifetime to cap against, in seconds.
	 *
	 * `nonce_life` is a TWO-argument filter in core:
	 *
	 *     $nonce_life = apply_filters( 'nonce_life', DAY_IN_SECONDS, $action );
	 *
	 * Applying it with one argument is not merely incomplete — a callback
	 * that declares both parameters as required (the documented shape, and
	 * what a site branching per action must write) raises ArgumentCountError
	 * the moment we call it. That fatal lands in the shutdown cache write,
	 * so the visitor still sees a perfectly normal page while the sidecar is
	 * never written: the entry then keeps the FULL configured lifetime
	 * carrying a dead nonce, which is precisely the bug #236 set out to fix.
	 * Worse, the entry stays that way until a purge, even after the site
	 * removes whatever customised the lifetime.
	 *
	 * We are inspecting rendered markup, so we cannot know which action
	 * minted the nonce we found. Two consequences:
	 *
	 * 1. We pass `''` as the action. A per-action callback therefore sees
	 *    the same "unknown action" value core itself passes when a nonce is
	 *    created with no action, and can branch on it deliberately.
	 * 2. A page may carry nonces from SEVERAL actions with different
	 *    lifetimes. The entry can only have one TTL, so the safe choice is
	 *    the SHORTEST lifetime any action on the site resolves to — capping
	 *    to a longer one would serve a dead nonce for the shorter action.
	 *    Sites can narrow this with `xspeed_cache_nonce_life_actions`.
	 *
	 * @param string $html Response body being cached.
	 * @return int Nonce lifetime in seconds (0 = do not cap).
	 */
	private static function nonce_life_seconds( string $html ): int {
		/**
		 * Filter the nonce actions whose lifetimes are consulted when
		 * capping a cache entry.
		 *
		 * The default `''` is the "action unknown" case — we are reading
		 * rendered HTML, not minting a nonce. A site whose `nonce_life`
		 * callback shortens specific actions can list them here so the cap
		 * accounts for the shortest one that could appear on the page.
		 *
		 * @since 1.1.8
		 * @param string[] $actions Nonce actions to resolve.
		 * @param string   $html    The response body being cached.
		 */
		$actions = (array) apply_filters( 'xspeed_cache_nonce_life_actions', array( '' ), $html );
		if ( empty( $actions ) ) {
			$actions = array( '' );
		}

		$shortest = 0;
		foreach ( $actions as $action ) {
			// Both arguments, exactly as core passes them.
			$life = (int) apply_filters( 'nonce_life', DAY_IN_SECONDS, (string) $action );
			if ( $life < 1 ) {
				continue;
			}
			if ( 0 === $shortest || $life < $shortest ) {
				$shortest = $life;
			}
		}

		return $shortest;
	}

	public static function nonce_capped_ttl( string $html, int $ttl ): int {
		if ( ! self::response_has_nonce( $html ) ) {
			return $ttl;
		}

		$nonce_life = self::nonce_life_seconds( $html );
		if ( $nonce_life < 1 ) {
			return $ttl;
		}

		// Half of nonce_life is the GUARANTEED-valid remainder — see above.
		$guaranteed = max( 1, intdiv( $nonce_life, 2 ) );
		$capped     = ( $ttl > 0 ) ? min( $ttl, $guaranteed ) : $guaranteed;

		/**
		 * Filter the nonce-capped TTL for a cache entry.
		 *
		 * Escape hatch for a site whose nonce-shaped markup is decorative —
		 * return the uncapped $ttl to keep the configured lifetime. Most
		 * sites should leave this alone: serving a dead nonce breaks every
		 * anonymous form on the page.
		 *
		 * @param int    $capped     TTL after the nonce cap (seconds).
		 * @param int    $ttl        TTL before the cap (seconds).
		 * @param int    $nonce_life Current nonce lifetime (seconds).
		 * @param string $html       The response body being cached.
		 */
		return (int) apply_filters( 'xspeed_cache_nonce_ttl_cap', $capped, $ttl, $nonce_life, $html );
	}

	/**
	 * Store a Markdown answer under its own `|md` key, opt-in only.
	 *
	 * Only a 200 response the server actually sent as Markdown is kept. If
	 * nothing on the site negotiates Markdown, WordPress answers with the
	 * HTML page, and storing that again under a second key would only
	 * double the cache. The HTML transforms (final-html filter, minify,
	 * signature) are skipped: they would corrupt a Markdown body. Nothing
	 * goes to the static tree, which the web server serves as HTML, so the
	 * drop-in and the PHP path are the only ways back to this entry.
	 *
	 * @param string $buffer      This chunk, returned unchanged.
	 * @param string $full        The whole response body.
	 * @param int    $status      The response status.
	 * @param ?string $asset_stamp Asset-purge stamp from when the buffer opened.
	 */
	private static function store_markdown_variant( string $buffer, string $full, int $status, ?string $asset_stamp ): string {
		if ( 200 !== $status || ! self::is_markdown_type( self::response_content_type() ) ) {
			return $buffer;
		}
		// The same write-time guards finalize_buffer() applies to HTML.
		// A translation plugin's outer buffer has not run yet, so these
		// bytes may be untranslated; the deferred writer handles HTML only.
		if ( self::query_string_blocks_write()
			|| self::assets_purged_since( $asset_stamp )
			|| self::translation_plugin_active() ) {
			return $buffer;
		}

		/*
		 * A DONOTCACHEPAGE defined before the buffer opened was already
		 * honoured by should_cache(), along with every visitor gate. One
		 * defined during the render is, in practice, the Markdown plugin
		 * protecting the HTML key from its own answer: SEOPress defines it on
		 * every Markdown response. This entry has its own key, so that is the
		 * one case the site opted into. A site that wants the constant to win
		 * here as well can say so.
		 */
		if ( self::donotcachepage_blocks_write() ) {
			/**
			 * Filter: xspeed_markdown_cache_respects_donotcachepage
			 *
			 * Whether a DONOTCACHEPAGE defined during the render also stops the
			 * opt-in Markdown entry from being stored. Default false.
			 *
			 * @param bool $respect Whether to skip the write.
			 */
			if ( (bool) apply_filters( 'xspeed_markdown_cache_respects_donotcachepage', false ) ) {
				return $buffer;
			}
		}

		self::ensure_host_dir();
		$key = self::cache_key();
		$markdown = self::publish_page( self::cache_file_for( $key ), $full, $asset_stamp );
		// 0: an assets purge opened during the render; false: the write failed.
		if ( ! $markdown ) {
			return $buffer;
		}
		// Replays text/markdown on a HIT, and the per-entry edge hold.
		self::write_meta( $key, $full );

		return $buffer;
	}

	/**
	 * Keep at most Cart_Vary::MAX_COPIES cart copies of the page $key belongs
	 * to, dropping the oldest. A bot that changes its cart on every request
	 * would otherwise add a copy of every page it opens per cart state. The
	 * plain copy is never touched. (#649)
	 *
	 * @param string $key A key from cache_key(); a plain key prunes nothing.
	 * @return int Copies removed.
	 */
	public static function prune_cart_copies( string $key ): int {
		$dot = strpos( $key, '.c' );
		if ( false === $dot ) {
			return 0;
		}
		$dir    = dirname( self::cache_file_for( $key ) );
		$copies = glob( $dir . '/' . substr( $key, 0, $dot ) . '.c*.html' ) ?: array();
		$excess = count( $copies ) - Cart_Vary::MAX_COPIES;
		if ( $excess <= 0 ) {
			return 0;
		}
		$mtimes = array();
		foreach ( $copies as $file ) {
			$mtimes[ $file ] = (int) @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a copy removed by a concurrent purge just sorts first.
		}
		asort( $mtimes );
		$removed = 0;
		foreach ( array_slice( array_keys( $mtimes ), 0, $excess ) as $file ) {
			if ( self::delete_cart_copy( $file ) ) {
				++$removed;
			}
		}
		return $removed;
	}

	/**
	 * Remove one cart copy, its metadata and its compressed copies.
	 *
	 * The sidecars go only after the body is gone: a refused body keeps the
	 * headers and compressed copies it is still served with.
	 *
	 * @param string $file Absolute path to a cart copy's HTML.
	 * @return bool Whether this call removed the body.
	 */
	protected static function delete_cart_copy( string $file ): bool {
		// Not patiently(): this runs while a visitor's page is stored, and a
		// stuck lock held that visitor for up to 15 s (#1128). A copy kept
		// now is pruned by the next store.
		return Asset_Combiner::with_asset_lock( $file, static function () use ( $file ): bool {
			clearstatcache( true, $file );
			if ( ! is_file( $file ) || ! Cache_GC::retain_page_assets( $file ) ) { return false; }
			wp_delete_file( $file ); clearstatcache( true, $file );
			if ( file_exists( $file ) ) { return false; }
			foreach ( array( substr( $file, 0, -5 ) . '.meta', $file . '.br', self::brotli_size_sidecar( $file . '.br' ) ) as $path ) {
				if ( is_file( $path ) ) { wp_delete_file( $path ); }
			}
			return true;
		} );
	}

	private static function write_meta( string $key, string $html = '' ): void {
		$content_type = self::response_content_type();
		$status       = function_exists( 'http_response_code' ) ? (int) http_response_code() : 200;

		$meta            = array();
		$is_default_type = ( '' === $content_type || false !== stripos( $content_type, 'text/html' ) );
		if ( ! $is_default_type ) {
			$meta['content_type'] = $content_type;
		}
		if ( 200 !== $status && $status > 0 ) {
			$meta['status'] = $status;
		}

		// Per-content TTL (seconds). The drop-in and static fast paths can't
		// call is_expired() / the xspeed_cache_max_age filter (they run before
		// WP), so persist the resolved max-age here whenever it differs from
		// the plain page TTL — e.g. the Pro feed cache's 12h vs the 24h page
		// default. The fast paths read this to expire correctly. (FBS-82407)
		// This MUST resolve the TTL the same way is_expired() does, including
		// the per-post override — the sidecar is the only channel that can
		// carry a per-entry TTL into the pre-boot fast paths. Omitting the
		// override here left an editor's "expire this post after 1h" visible
		// to the engine but invisible to the drop-in, which kept serving the
		// entry until the global lifetime elapsed (#240 AC#3). Handing the
		// filter the same base as is_expired() also keeps a filter that
		// SCALES its input (e.g. $max_age * 2) consistent between the two.
		$opts          = Settings_Manager::get( 'cache' );
		$default_ttl   = (int) $opts['cache_expiry'] * HOUR_IN_SECONDS;
		$max_age       = $default_ttl;
		$post_override = Cache_Rules::expiry_override_seconds_for_post( Cache_Rules::current_post_id() );
		if ( null !== $post_override ) {
			$max_age = $post_override;
		}
		/** This filter is documented in includes/class-cache.php */
		$ttl = (int) apply_filters( 'xspeed_cache_max_age', $max_age );

		// A response carrying a nonce may not outlive that nonce, however
		// long the site's configured lifetime is (#236). This runs AFTER the
		// max-age filter so it caps whatever the filter resolved rather than
		// being overridden by it — a Pro module lengthening the TTL must not
		// be able to reintroduce a dead nonce.
		$ttl = self::nonce_capped_ttl( $html, $ttl );

		if ( $ttl > 0 && $ttl !== $default_ttl ) {
			$meta['ttl'] = $ttl;
		}

		// This entry's edge headers, when they differ from the site-wide set
		// baked into the drop-in. The sidecar is the only channel that can
		// carry a per-page answer into the pre-boot fast path, and the drop-in
		// REPLACES the baked set with it rather than merging: the two describe
		// the same response, so merging would leave the baked lifetime in
		// place beside the hold meant to overrule it.
		//
		// The lifetime resolved above goes with it, under the same condition
		// as the `ttl` key: a page that does not follow the site's lifetime
		// may not be kept at the edge past its own either.
		$edge = self::per_entry_edge_headers( isset( $meta['ttl'] ) ? $ttl : null );
		if ( array() !== $edge ) {
			$meta['edge_headers'] = $edge;
		}

		// Nothing to replay → no sidecar.
		if ( empty( $meta ) ) {
			return;
		}

		$payload = wp_json_encode( $meta );
		if ( false === $payload ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents -- our own cache dir; WP_Filesystem needs admin creds unavailable on a frontend shutdown write.
		file_put_contents( self::cache_meta_for( $key ), $payload, LOCK_EX );
	}

	/** @see Cache_Ops::post_change_is_cacheable_content() */
	protected static function post_change_is_cacheable_content( $post_id, $post, string $event ): bool {
		return Cache_Ops::post_change_is_cacheable_content( $post_id, $post, $event );
	}

	/** @see Cache_Ops::presentation_post_types() */
	public static function presentation_post_types(): array {
		return Cache_Ops::presentation_post_types();
	}

	/** @see Cache_Ops::invalidation_for_hook() */
	protected static function invalidation_for_hook( string $hook ): array {
		return Cache_Ops::invalidation_for_hook( $hook );
	}


	/** @see Cache_Ops::on_save_post() */
	public static function on_save_post( $post_id, $post = null ): void {
		Cache_Ops::on_save_post( $post_id, $post );
	}

	/**
	 * Reasons a change that would have cleared only its own pages cleared
	 * the whole site, published as `fallback` in the purge context.
	 *
	 * - THEME_LIST: the change alters a post or comment list the theme draws
	 *   on pages the rules cannot name.
	 * - LIMIT: the affected pages are more than Affected_Pages::LIMIT.
	 * - PENDING: the save never reached `wp_after_insert_post`, so there was
	 *   no before-copy to work the old address out from.
	 * - FILTER: `xspeed_purge_affected_pages` returned false.
	 * - LISTING: the record of pages that run a post list of their own
	 *   (Listing_Pages) cannot answer: a page of the type went unrecorded at
	 *   its cap, more than Affected_Pages::LIMIT pages of the type would
	 *   have to be named, or the index does not read back. Or the pages it
	 *   named took the list past Affected_Pages::LIMIT.
	 *
	 * Every other purge publishes ''. A post type that always purges the
	 * whole site (a WooCommerce product) is a choice, not a fallback, and
	 * publishes '' too.
	 */
	public const FALLBACK_THEME_LIST = 'theme_list';
	public const FALLBACK_LIMIT      = 'limit';
	public const FALLBACK_PENDING    = 'pending';
	public const FALLBACK_FILTER     = 'filter';
	public const FALLBACK_LISTING    = 'listing';

	/**
	 * Posts noted by on_save_post() for a narrow purge, keyed by ID.
	 *
	 * @var array<int,bool>
	 */
	protected static $pending_saves = array();

	/**
	 * Posts whose save purged their pages in this request, keyed by ID. That
	 * purge named page 1 of the posts page, so a sticky change made after
	 * it (the classic editor and Quick Edit stick after saving) has nothing
	 * left to clear there.
	 *
	 * @var array<int,bool>
	 */
	protected static $saves_purged = array();

	/** @see Cache_Ops::on_after_insert_post() */
	public static function on_after_insert_post( $post_id, $post = null, $update = false, $post_before = null ): void {
		Cache_Ops::on_after_insert_post( $post_id, $post, $update, $post_before );
	}

	/** Meta WordPress rewrites on every save, which says nothing about the page. */
	protected const SAVE_NOISE_META = array( '_edit_lock', '_edit_last', '_encloseme', '_pingme' );

	/** @see Cache_Ops::repeats_block_editor_save() */
	protected static function repeats_block_editor_save( \WP_Post $post, ?\WP_Post $before ): bool {
		return Cache_Ops::repeats_block_editor_save( $post, $before );
	}

	/** @see Cache_Ops::save_fingerprint() */
	protected static function save_fingerprint( \WP_Post $post ): string {
		return Cache_Ops::save_fingerprint( $post );
	}

	/**
	 * A save that never reached `wp_after_insert_post` still purges.
	 *
	 * `wp_insert_post()` called with `$fire_after_hooks = false` leaves that
	 * hook to its caller, and a caller can fail to fire it. Without this, the
	 * save would purge nothing at all. Site-wide, because there is no
	 * before-copy to work out the old address from.
	 */
	public static function flush_pending_saves(): void {
		if ( array() === self::$pending_saves ) {
			return;
		}
		$ids                 = array_keys( self::$pending_saves );
		self::$pending_saves = array();
		self::purge_all(
			'post:pending',
			null,
			array(
				'scope'    => 'site',
				'intent'   => 'content',
				'urls'     => array(),
				'fallback' => self::FALLBACK_PENDING,
			)
		);
		foreach ( $ids as $id ) {
			Affected_Pages::forget( (int) $id );
		}
	}

	/** @see Cache_Ops::on_pre_post_update() */
	public static function on_pre_post_update( $post_id, $data = array() ): void {
		Cache_Ops::on_pre_post_update( $post_id, $data );
	}

	/** @see Cache_Ops::on_sticky_posts_change() */
	public static function on_sticky_posts_change( $old_value, $value ): void {
		Cache_Ops::on_sticky_posts_change( $old_value, $value );
	}

	/** @see Cache_Ops::on_sticky_posts_added() */
	public static function on_sticky_posts_added( $option, $value ): void {
		Cache_Ops::on_sticky_posts_added( $option, $value );
	}

	/** @see Cache_Ops::narrow_purge_applies() */
	protected static function narrow_purge_applies( string $post_type ): bool {
		return Cache_Ops::narrow_purge_applies( $post_type );
	}

	/** @see Cache_Ops::purge_post_change() */
	protected static function purge_post_change( \WP_Post $post, ?\WP_Post $before, string $cause ): void {
		Cache_Ops::purge_post_change( $post, $before, $cause );
	}

	/** @see Cache_Ops::on_post_removed() */
	public static function on_post_removed( $post_id, $post = null ): void {
		Cache_Ops::on_post_removed( $post_id, $post );
	}

	/** @see Cache_Ops::on_comment_status() */
	public static function on_comment_status( $comment_id, $status = '' ): void {
		Cache_Ops::on_comment_status( $comment_id, $status );
	}

	/** @see Cache_Ops::on_comment_post() */
	public static function on_comment_post( $comment_id, $approved = 0, $data = array() ): void {
		Cache_Ops::on_comment_post( $comment_id, $approved, $data );
	}

	/** @see Cache_Ops::on_user_change() */
	public static function on_user_change( $user_id ): void {
		Cache_Ops::on_user_change( $user_id );
	}

	/** @see Cache_Ops::purge_product() */
	public static function purge_product( $product ): void {
		Cache_Ops::purge_product( $product );
	}

	/** @see Cache_Ops::product_page_urls() */
	protected static function product_page_urls( int $product_id ): array {
		return Cache_Ops::product_page_urls( $product_id );
	}

	/**
	 * Posts whose save_post is running in this request, keyed by ID, with
	 * the post as saved. Set before any other save_post listener and cleared
	 * after the last one.
	 *
	 * @var array<int,\WP_Post|null>
	 */
	protected static $saves_under_way = array();

	/** @see Cache_Ops::on_post_save_start() */
	public static function on_post_save_start( $post_id, $post = null ): void {
		Cache_Ops::on_post_save_start( $post_id, $post );
	}

	/** Seconds a post save may wait for locks, across all of its purges. */
	public const SAVE_LOCK_PATIENCE = 2.0;

	/** @see Cache_Ops::on_post_save_end() */
	public static function on_post_save_end( $post_id ): void {
		Cache_Ops::on_post_save_end( $post_id );
	}

	/** @see Cache_Ops::save_purge_under_way() */
	protected static function save_purge_under_way( int $post_id ): bool {
		return Cache_Ops::save_purge_under_way( $post_id );
	}

	/** @see Cache_Ops::comment_purge_urls() */
	protected static function comment_purge_urls( \WP_Post $post ): array {
		return Cache_Ops::comment_purge_urls( $post );
	}

	/** @see Cache_Ops::product_listing_urls() */
	protected static function product_listing_urls( \WP_Post $product ): array {
		return Cache_Ops::product_listing_urls( $product );
	}

	/**
	 * Test seam for response_status(). Null reads http_response_code().
	 *
	 * @var int|null
	 */
	protected static $response_status_override = null;

	/**
	 * Set once maybe_start_cache() has put a 404 off to the end of its hook,
	 * so the second run goes ahead.
	 *
	 * @var bool
	 */
	protected static $deferred_404 = false;

	/**
	 * The status this response is sending, or null when PHP has none to
	 * report (WP-CLI, or before anything set one).
	 */
	private static function response_status(): ?int {
		if ( null !== self::$response_status_override ) {
			return self::$response_status_override;
		}
		$code = function_exists( 'http_response_code' ) ? http_response_code() : false;
		return false === $code ? null : (int) $code;
	}

	/** @see Cache_Ops::set_response_status_for_tests() */
	public static function set_response_status_for_tests( ?int $status ): void {
		Cache_Ops::set_response_status_for_tests( $status );
	}

	/** @see Cache_Ops::reset_saves_under_way() */
	public static function reset_saves_under_way(): void {
		Cache_Ops::reset_saves_under_way();
	}

	/** @see Cache_Ops::purge_cart_copies() */
	public static function purge_cart_copies(): int {
		return Cache_Ops::purge_cart_copies();
	}

	/** @see Cache_Ops::purge_product_object() */
	public static function purge_product_object( $product ): void {
		Cache_Ops::purge_product_object( $product );
	}

	/**
	 * Stock writes wc_update_product_stock() has opened in this request,
	 * keyed by product ID: true once the save inside the write has purged.
	 *
	 * Entries are removed when the write's *_set_stock arrives, so this
	 * holds only writes still in progress.
	 *
	 * @var array<int,bool>
	 */
	protected static $stock_writes = array();

	/** @see Cache_Ops::on_product_saved() */
	public static function on_product_saved( $product ): void {
		Cache_Ops::on_product_saved( $product );
	}

	/** @see Cache_Ops::on_product_stock_write() */
	public static function on_product_stock_write( $product ): void {
		Cache_Ops::on_product_stock_write( $product );
	}

	/** @see Cache_Ops::on_product_stock_set() */
	public static function on_product_stock_set( $product ): void {
		Cache_Ops::on_product_stock_set( $product );
	}

	/** @see Cache_Ops::reset_stock_writes() */
	public static function reset_stock_writes(): void {
		Cache_Ops::reset_stock_writes();
	}

	/** @see Cache_Ops::product_id_of() */
	protected static function product_id_of( $product ): int {
		return Cache_Ops::product_id_of( $product );
	}

	/**
	 * Re-entry guard for the purge-event contract.
	 *
	 * A listener on `xspeed_after_purge_url` legitimately purges its own
	 * layer, and a server-cache or CDN adapter that calls back into xSpeed
	 * while doing so re-enters this method — unbounded, because each pass
	 * looks like a fresh purge.
	 *
	 * A single global flag stops too much: a nested purge of a DIFFERENT URL is
	 * a real purge whose listeners must hear about it. But a per-request
	 * "already published" set stops too much in the other direction — a
	 * network purge loops every blog in one request, and on a subdirectory
	 * network they share a host, so blogs 2..N would be silently skipped. It
	 * also grows for the life of the process.
	 *
	 * So the guard tracks what is IN FLIGHT, not what has been published: a
	 * target is marked while its own dispatch is on the stack and unmarked
	 * when it returns. Re-entering the same target recurses, so it is refused;
	 * purging the same URL again later is a new event and publishes. The set
	 * is bounded by call depth rather than by how many URLs a request touches.
	 *
	 * @var array<string,bool>
	 */
	protected static $purge_events_in_flight = array();

	/** Monotonic count used to detect whether a delegated purge published. */
	protected static $purge_event_sequence = 0;

	/** @see Cache_Ops::dispatch_purge_event() */
	protected static function dispatch_purge_event( string $hook, array $context ): void {
		Cache_Ops::dispatch_purge_event( $hook, $context );
	}

	/** @see Cache_Ops::do_action_isolated() */
	public static function do_action_isolated( string $hook, $arg ): void {
		Cache_Ops::do_action_isolated( $hook, $arg );
	}

	/** @see Cache_Ops::log_purge_listener_error() */
	protected static function log_purge_listener_error( string $hook, \Throwable $e ): void {
		Cache_Ops::log_purge_listener_error( $hook, $e );
	}

	/** @see Cache_Ops::reset_purge_events() */
	public static function reset_purge_events(): void {
		Cache_Ops::reset_purge_events();
	}

	/** @see Cache_Ops::forward_to_server_caches() */
	protected static function forward_to_server_caches( array $context ): void {
		Cache_Ops::forward_to_server_caches( $context );
	}

	/** @see Cache_Ops::host_port_of() */
	protected static function host_port_of( array $parts ): string {
		return Cache_Ops::host_port_of( $parts );
	}

	protected static $forward_operation_owner = null;

	/** @see Cache_Ops::in_forward_operation() */
	protected static function in_forward_operation( callable $action ) {
		return Cache_Ops::in_forward_operation( $action );
	}

	/** @see Cache_Ops::purge_url() */
	public static function purge_url( string $url, string $cause = 'manual', ?int &$kept = null ): int {
		return Cache_Ops::purge_url( $url, $cause, $kept );
	}

	/** @see Cache_Ops::purge_one_url() */
	protected static function purge_one_url( string $url, string $cause, ?int &$kept, bool $batch_member ): int {
		return Cache_Ops::purge_one_url( $url, $cause, $kept, $batch_member );
	}

	/** @see Cache_Ops::purge_url_files() */
	protected static function purge_url_files( string $url, string $cause ): int {
		return Cache_Ops::purge_url_files( $url, $cause );
	}

	/**
	 * The batch purge_urls() is collecting, or null outside one.
	 *
	 * @var array{url:string,host:string,path:string,removed:int,urls:array<string,bool>,forward_owner:object|null}|null
	 */
	protected static $url_batch = null;

	/**
	 * The caches in front of PHP that took a purge while a report is open,
	 * keyed by label, or null when no report is open.
	 *
	 * @var array<string,bool>|null
	 */
	protected static $forward_report = null;

	/** @var object|null Identity of the caller collecting forwarding labels. */
	protected static $forward_report_owner = null;

	/** @see Cache_Ops::note_purge_forwarded() */
	public static function note_purge_forwarded( string $layer ): void {
		Cache_Ops::note_purge_forwarded( $layer );
	}

	/** @see Cache_Ops::report_forwarding() */
	public static function report_forwarding( callable $purge ): array {
		return Cache_Ops::report_forwarding( $purge );
	}

	/**
	 * Set while purge_url_reported() runs, so purge_url() leaves the
	 * purge-log row to it. Null otherwise.
	 *
	 * @var bool|null
	 */
	protected static $reported_url_purge = null;

	/** Collector belonging to the active single-URL operation, rather than its nested listeners. */
	protected static $url_purge_owner = null;

	/**
	 * Cached page files purge_url() found but kept, because the safety check
	 * on their linked assets failed. Read by purge_url_reported(), so an
	 * operator is told the page is still cached instead of "already cold".
	 *
	 * @var int
	 */
	protected static $url_kept = 0;

	/** @see Cache_Ops::purge_url_reported() */
	public static function purge_url_reported( string $url, string $cause ): array {
		return Cache_Ops::purge_url_reported( $url, $cause );
	}

	/** @see Cache_Ops::purge_urls() */
	public static function purge_urls( array $urls, string $cause = 'manual', string $intent = 'content', ?int &$kept = null ): int {
		return Cache_Ops::purge_urls( $urls, $cause, $intent, $kept );
	}

	/** @see Cache_Ops::purge_urls_owned() */
	protected static function purge_urls_owned( array $urls, string $cause, string $intent, ?int &$kept ): int {
		return Cache_Ops::purge_urls_owned( $urls, $cause, $intent, $kept );
	}

	/** @see Cache_Ops::purge_url_batch() */
	protected static function purge_url_batch( array $urls, string $cause, string $intent, ?int &$kept ): int {
		return Cache_Ops::purge_url_batch( $urls, $cause, $intent, $kept );
	}

	/** @see Cache_Ops::current_purge_host() */
	protected static function current_purge_host(): string {
		return Cache_Ops::current_purge_host();
	}

	/** @see Cache_Ops::canonical_purge_url() */
	protected static function canonical_purge_url( string $host, string $path, string $query = '', string $url_scheme = '' ): string {
		return Cache_Ops::canonical_purge_url( $host, $path, $query, $url_scheme );
	}

	/** @see Cache_Ops::purge_local() */
	public static function purge_local( ?string $host = null ): array {
		return Cache_Ops::purge_local( $host );
	}

	/** @see Cache_Ops::purge_local_files() */
	protected static function purge_local_files( ?string $host ): array {
		return Cache_Ops::purge_local_files( $host );
	}

	/** @see Cache_Ops::flush_object_cache() */
	public static function flush_object_cache( bool $network_wide = false ): bool {
		return Cache_Ops::flush_object_cache( $network_wide );
	}

	/** @var string Why the last flush_object_cache() call was refused, or ''. */
	protected static $object_flush_refusal = '';

	/** @see Cache_Ops::object_flush_refusal() */
	public static function object_flush_refusal(): string {
		return Cache_Ops::object_flush_refusal();
	}

	/** @see Cache_Ops::may_flush_network() */
	protected static function may_flush_network(): bool {
		return Cache_Ops::may_flush_network();
	}

	/** @see Cache_Ops::refuse_network_flush() */
	protected static function refuse_network_flush( bool $widened ): bool {
		return Cache_Ops::refuse_network_flush( $widened );
	}

	/** @see Cache_Ops::object_cache_is_foreign() */
	public static function object_cache_is_foreign(): bool {
		return Cache_Ops::object_cache_is_foreign();
	}

	/** @see Cache_Ops::foreign_object_cache_owner() */
	public static function foreign_object_cache_owner(): string {
		return Cache_Ops::foreign_object_cache_owner();
	}

	/** @see Cache_Ops::foreign_object_cache_reason() */
	public static function foreign_object_cache_reason(): string {
		return Cache_Ops::foreign_object_cache_reason();
	}

	/** Whether this request already logged a skipped foreign flush. */
	protected static $foreign_flush_noted = false;

	/** @see Cache_Ops::note_foreign_flush_skipped() */
	public static function note_foreign_flush_skipped(): void {
		Cache_Ops::note_foreign_flush_skipped();
	}

	/**
	 * Causes of automatic purges that change nothing the object cache holds:
	 * xSpeed's own page-cache settings. Content and presentation purges are
	 * recognised by their intent instead; see purge_flushes_object_cache().
	 */
	protected const OBJECT_CACHE_KEEP_CAUSES = array(
		'settings change',
		'page cache toggled',
		'tablet_separate changed',
		'mobile_separate changed',
		'edge device keying changed',
		'cdn settings change',
	);

	/** @see Cache_Ops::purge_flushes_object_cache() */
	public static function purge_flushes_object_cache( string $cause, string $intent = 'complete' ): bool {
		return Cache_Ops::purge_flushes_object_cache( $cause, $intent );
	}

	/** @see Cache_Ops::purge_all() */
	public static function purge_all( string $cause = 'manual', ?string $host = null, array $invalidation = array(), ?bool &$local_complete = null ) {
		return Cache_Ops::purge_all( $cause, $host, $invalidation, $local_complete );
	}

	/** @see Cache_Ops::purge_all_owned() */
	protected static function purge_all_owned( string $cause, ?string $host, array $invalidation, ?bool &$local_complete ) {
		return Cache_Ops::purge_all_owned( $cause, $host, $invalidation, $local_complete );
	}

	/** @see Cache_Ops::purge_listeners_ready() */
	protected static function purge_listeners_ready(): bool {
		return Cache_Ops::purge_listeners_ready();
	}

	/**
	 * Purge announcements waiting for `wp_loaded`, one per host and scope.
	 *
	 * @var array<string,callable>
	 */
	protected static $held_announcements = array();

	/** @see Cache_Ops::hold_purge_announcement() */
	protected static function hold_purge_announcement( callable $announce, string $key ): void {
		Cache_Ops::hold_purge_announcement( $announce, $key );
	}

	/** @see Cache_Ops::release_held_purge_announcement() */
	public static function release_held_purge_announcement(): void {
		Cache_Ops::release_held_purge_announcement();
	}

	/** @see Cache_Ops::purge_after_upgrade() */
	public static function purge_after_upgrade( $upgrader = null, $hook_extra = array() ) {
		return Cache_Ops::purge_after_upgrade( $upgrader, $hook_extra );
	}

	/**
	 * Whether this request's upgrader removed an existing copy.
	 *
	 * @var bool
	 */
	protected static $upgrade_cleared_destination = false;

	/**
	 * How many `upgrader_process_complete` dispatches are on the stack.
	 *
	 * @var int
	 */
	protected static $upgrade_dispatch_depth = 0;

	/** @see Cache_Ops::note_upgrade_dispatch() */
	public static function note_upgrade_dispatch(): void {
		Cache_Ops::note_upgrade_dispatch();
	}

	/** @see Cache_Ops::forget_cleared_destination() */
	public static function forget_cleared_destination(): void {
		Cache_Ops::forget_cleared_destination();
	}

	/**
	 * Whether the destination this run installs into was already there.
	 *
	 * Null while unknown — an upgrader whose target we cannot work out keeps
	 * the old behaviour rather than being guessed at.
	 *
	 * @var bool|null
	 */
	protected static $upgrade_destination_existed = null;

	/**
	 * The folder name that answer was measured against, so the destination
	 * WordPress reports on `upgrader_clear_destination` can be checked
	 * against it. Empty when nothing was measured.
	 *
	 * @var string
	 */
	protected static $upgrade_destination_folder = '';

	/** @see Cache_Ops::note_destination_state() */
	public static function note_destination_state( $source, $remote_src = '', $upgrader = null, $hook_extra = array() ) {
		return Cache_Ops::note_destination_state( $source, $remote_src, $upgrader, $hook_extra );
	}

	/** @see Cache_Ops::upgrade_destination_root() */
	protected static function upgrade_destination_root( $upgrader, array $hook_extra ): ?string {
		return Cache_Ops::upgrade_destination_root( $upgrader, $hook_extra );
	}

	/** @see Cache_Ops::note_cleared_destination() */
	public static function note_cleared_destination( $removed, $local_destination = '', $remote_destination = '', $hook_extra = array() ) {
		return Cache_Ops::note_cleared_destination( $removed, $local_destination, $remote_destination, $hook_extra );
	}

	/** @see Cache_Ops::upgrade_produced_something() */
	public static function upgrade_produced_something( $upgrader ): bool {
		return Cache_Ops::upgrade_produced_something( $upgrader );
	}

	/** @see Cache_Ops::upgrade_should_purge() */
	public static function upgrade_should_purge( array $hook_extra, bool $destination_cleared = false ): bool {
		return Cache_Ops::upgrade_should_purge( $hook_extra, $destination_cleared );
	}

	/** @see Cache_Ops::upgrade_replaced_code() */
	public static function upgrade_replaced_code( array $hook_extra, ?bool $destination_cleared = null ): bool {
		return Cache_Ops::upgrade_replaced_code( $hook_extra, $destination_cleared );
	}

	/** @see Cache_Ops::purge_for_upgrade() */
	protected static function purge_for_upgrade(): void {
		Cache_Ops::purge_for_upgrade();
	}

	/** @see Cache_Ops::purge_after_auto_updates() */
	public static function purge_after_auto_updates( $results = array() ): void {
		Cache_Ops::purge_after_auto_updates( $results );
	}

	/** @see Cache_Ops::auto_updates_should_purge() */
	public static function auto_updates_should_purge( array $results ): bool {
		return Cache_Ops::auto_updates_should_purge( $results );
	}

	/** @see Cache_Ops::auto_updates_touch_xspeed() */
	protected static function auto_updates_touch_xspeed( array $results ): bool {
		return Cache_Ops::auto_updates_touch_xspeed( $results );
	}

	/** @see Cache_Ops::purge_on_upgrade_enabled() */
	protected static function purge_on_upgrade_enabled(): bool {
		return Cache_Ops::purge_on_upgrade_enabled();
	}

	/** @see Cache_Ops::upgrade_touches_xspeed() */
	protected static function upgrade_touches_xspeed( array $hook_extra ): bool {
		return Cache_Ops::upgrade_touches_xspeed( $hook_extra );
	}

	/** @see Cache_Ops::self_update_plugins() */
	public static function self_update_plugins(): array {
		return Cache_Ops::self_update_plugins();
	}

	/** @see Cache_Ops::purge_render_caches() */
	public static function purge_render_caches( string $cause = 'manual' ): array {
		return Cache_Ops::purge_render_caches( $cause );
	}

	/**
	 * The per-type purge menu, LiteSpeed-style. Each entry is a cache type
	 * the user can purge individually from the admin-bar dropdown. `visible`
	 * controls whether the item shows (active + licensed module only) — it
	 * NEVER limits Purge All, which always sweeps everything on disk.
	 *
	 * Pro registers its own types (Critical CSS, Unused CSS, …) by filtering
	 * `xspeed_purge_types`, so Free degrades gracefully when Pro is absent.
	 *
	 * @return array<string,array{label:string,visible:bool}>
	 */
	public static function purge_types(): array {
		$minify_on = false;
		if ( class_exists( '\\XSpeed\\Settings_Manager' ) ) {
			$min       = Settings_Manager::get( 'minify' );
			$minify_on = ! empty( $min['minify_css'] ) || ! empty( $min['minify_js'] ) || ! empty( $min['combine_css'] ) || ! empty( $min['combine_js'] );
		}
		// Shown only while xSpeed's own drop-in is the object cache. Another
		// plugin's (Object Cache Pro, Redis Object Cache) also makes
		// wp_using_ext_object_cache() true, and the purge leaves a foreign
		// cache alone, so the item reloaded the page and flushed nothing.
		// (#1130)
		$oc_on = function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache()
			&& isset( $GLOBALS['wp_object_cache'] ) && $GLOBALS['wp_object_cache'] instanceof \XSpeed_Object_Cache;

		$types = array(
			'all'    => array(
				'label'   => __( 'Purge All', 'xspeed' ),
				'visible' => true,
			),
			'page'   => array(
				'label'   => __( 'Purge Page / Static Cache', 'xspeed' ),
				'visible' => true,
			),
			'assets' => array(
				'label'   => __( 'Purge CSS / JS Cache', 'xspeed' ),
				'visible' => $minify_on,
			),
			'object' => array(
				'label'   => __( 'Purge Object Cache', 'xspeed' ),
				'visible' => $oc_on,
			),
			'rest'   => array(
				'label'   => __( 'Purge REST Cache', 'xspeed' ),
				'visible' => true,
			),
		);

		/**
		 * Filter the admin-bar purge-type menu. Pro modules add their own
		 * (Critical CSS, Unused CSS, CDN). Adding a type here only adds a
		 * MENU item — purge_type() must know how to handle the same slug.
		 *
		 * @param array $types Map of slug => [label, visible].
		 */
		return (array) apply_filters( 'xspeed_purge_types', $types );
	}

	/** @see Cache_Ops::purge_type() */
	public static function purge_type( string $type, string $cause = 'manual' ): int {
		return Cache_Ops::purge_type( $type, $cause );
	}

	/** A module can refuse completion without converting an action callback into a fatal. */
	protected static bool $rest_purge_complete = true;

	/** @see Cache_Ops::purge_type_complete() */
	public static function purge_type_complete( string $type ): bool {
		return Cache_Ops::purge_type_complete( $type );
	}

	/** @see Cache_Ops::purge_type_owned() */
	protected static function purge_type_owned( string $type, string $cause ): int {
		return Cache_Ops::purge_type_owned( $type, $cause );
	}

	/**
	 * Whether a widget change already purged in this request.
	 *
	 * @var bool
	 */
	private static $widgets_purged = false;

	/**
	 * A widget option changed: purge when it is a widget's settings.
	 *
	 * @param string $option Option name.
	 */
	public static function on_widget_option_change( $option ): void {
		if ( is_string( $option ) && 0 === strpos( $option, 'widget_' ) ) {
			self::on_widgets_change();
		}
	}

	/**
	 * A widget was added, removed, moved or edited. Sidebars render on every
	 * page, so the whole site goes, once per request: one save writes both
	 * `sidebars_widgets` and the widget's own option.
	 *
	 * A Customizer publish writes the same options and purges on its own
	 * (on_customize_save()), so it is left to that.
	 */
	public static function on_widgets_change(): void {
		if ( self::$widgets_purged || did_action( 'customize_save' ) ) {
			return;
		}
		self::$widgets_purged = true;
		self::purge_all(
			'widgets',
			null,
			array(
				'scope'  => 'site',
				'intent' => 'presentation',
				'urls'   => array(),
			)
		);
	}

	/**
	 * Whether a theme-options or Additional CSS change already purged in
	 * this request.
	 *
	 * @var bool
	 */
	private static $presentation_purged = false;

	/**
	 * Options whose change alters how every page renders.
	 *
	 * @return string[]
	 */
	public static function presentation_options(): array {
		$options = array(
			'et_divi',  // Divi Theme Options, and its Customizer settings.
			'et_extra', // Extra, the other Elegant Themes theme on the same panel.
			// WordPress's own Settings screens print these on every page (the
			// title tag, the header, dates, the icon) and fire none of the
			// hooks above: a new Site Title stayed on every cached page until
			// it expired (#1128).
			'blogname',
			'blogdescription',
			'site_icon',
			'date_format',
			'time_format',
			'timezone_string',
			'gmt_offset',
			'start_of_week',
			'WPLANG',
			// Reading settings: which page is the front page, and how many
			// posts every listing shows.
			'show_on_front',
			'page_on_front',
			'page_for_posts',
			'posts_per_page',
			'blog_public',
		);

		/**
		 * Filter the options whose change clears the whole site because they
		 * change how every page renders, such as a theme's own options panel.
		 *
		 * @param string[] $options Option names.
		 */
		return (array) apply_filters( 'xspeed_presentation_options', $options );
	}

	/**
	 * A presentation option changed: purge the site, once per request.
	 *
	 * `updated_option` fires only when the value really changed, so saving
	 * the panel without a change costs nothing.
	 *
	 * @param string $option Option name.
	 */
	public static function on_presentation_option_change( $option ): void {
		if ( ! is_string( $option ) || ! in_array( $option, self::presentation_options(), true ) ) {
			return;
		}
		// A theme may write its options while rendering a page (a migration
		// flag, a timestamp). Visitor traffic must never be able to empty
		// the cache, which is what orders did before #243. Every real
		// settings save runs in wp-admin, admin-ajax, REST, cron or WP-CLI.
		if ( ! is_admin()
			&& ! wp_doing_ajax()
			&& ! wp_doing_cron()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		self::purge_presentation( 'option:' . $option );
	}

	/** @see Cache_Ops::on_custom_css_save() */
	public static function on_custom_css_save( $post_id, $post = null ): void {
		Cache_Ops::on_custom_css_save( $post_id, $post );
	}

	/**
	 * Purge the site for a presentation change, once per request.
	 *
	 * A Customizer publish writes the same option and post and purges on
	 * its own (on_customize_save()), so it is left to that. One Divi Theme
	 * Options save writes both et_divi and the Custom CSS post.
	 *
	 * @param string $cause Cause for the purge log.
	 */
	protected static function purge_presentation( string $cause ): void {
		if ( self::$presentation_purged || did_action( 'customize_save' ) ) {
			return;
		}
		self::$presentation_purged = true;
		self::purge_all(
			$cause,
			null,
			array(
				'scope'  => 'site',
				'intent' => 'presentation',
				'urls'   => array(),
			)
		);
	}

	/** @see Cache_Ops::on_customize_save() */
	public static function on_customize_save(): void {
		Cache_Ops::on_customize_save();
	}

	/** @see Cache_Ops::purge_assets() */
	public static function purge_assets( string $cause, bool $network = false, ?bool &$complete = null ): int {
		return Cache_Ops::purge_assets( $cause, $network, $complete );
	}

	/** @see Cache_Ops::purge_assets_owned() */
	protected static function purge_assets_owned( string $cause, bool $network = false, ?bool &$complete = null ): int {
		return Cache_Ops::purge_assets_owned( $cause, $network, $complete );
	}

	/** @see Cache_Ops::purge_pages() */
	protected static function purge_pages( ?bool &$complete = null ): int {
		return Cache_Ops::purge_pages( $complete );
	}

	/** @see Cache_Ops::purge_page_files() */
	protected static function purge_page_files(): int {
		return Cache_Ops::purge_page_files();
	}

	/** @see Cache_Ops::purge_type_unhandled() */
	protected static function purge_type_unhandled( string $type, string $cause ): int {
		return Cache_Ops::purge_type_unhandled( $type, $cause );
	}

	/** @see Cache_Ops::announce_purge() */
	public static function announce_purge( string $cause, int $removed, string $scope = 'site', string $intent = 'complete' ): void {
		Cache_Ops::announce_purge( $cause, $removed, $scope, $intent );
	}

	/** @see Cache_Ops::announce_local_purge() */
	protected static function announce_local_purge( string $cause, int $removed, string $scope = 'site', string $intent = 'complete' ): void {
		Cache_Ops::announce_local_purge( $cause, $removed, $scope, $intent );
	}

	/** @see Cache_Ops::record_partial_purge() */
	protected static function record_partial_purge( string $what, string $cause, ?int $count ): void {
		Cache_Ops::record_partial_purge( $what, $cause, $count );
	}

	/** @see Cache_Ops::purge_static_tree() */
	public static function purge_static_tree(): int {
		return Cache_Ops::purge_static_tree();
	}

	/** @see Cache_Ops::sweep_delete() */
	protected static function sweep_delete( string $file ): bool {
		return Cache_Ops::sweep_delete( $file );
	}

	/** @see Cache_Ops::sweep_delete_owned() */
	protected static function sweep_delete_owned( string $file ): bool {
		return Cache_Ops::sweep_delete_owned( $file );
	}

	/** @see Cache_Ops::retire_url_page() */
	protected static function retire_url_page( string $file ): int {
		return Cache_Ops::retire_url_page( $file );
	}

	/** @see Cache_Ops::retire_url_page_owned() */
	protected static function retire_url_page_owned( string $file ): bool {
		return Cache_Ops::retire_url_page_owned( $file );
	}

	/** @see Cache_Ops::retire_url_sidecar() */
	protected static function retire_url_sidecar( string $sidecar ): void {
		Cache_Ops::retire_url_sidecar( $sidecar );
	}

	/** @see Cache_Ops::sidecar_has_body() */
	protected static function sidecar_has_body( string $file ): bool {
		return Cache_Ops::sidecar_has_body( $file );
	}

	/** @see Cache_Ops::store_unreachable() */
	protected static function store_unreachable( string $base, string $dir, bool $listed = true ): bool {
		return Cache_Ops::store_unreachable( $base, $dir, $listed );
	}

	/** @see Cache_Ops::parent_hides() */
	protected static function parent_hides( string $path ): bool {
		return Cache_Ops::parent_hides( $path );
	}

	/** @see Cache_Ops::sweep_glob() */
	protected static function sweep_glob( string $pattern, int $flags = 0 ): array {
		return Cache_Ops::sweep_glob( $pattern, $flags );
	}

	/** @see Cache_Ops::rmtree_html() */
	protected static function rmtree_html( string $dir, array $skip = array() ): int {
		return Cache_Ops::rmtree_html( $dir, $skip );
	}

	/** @see Cache_Ops::vanished() */
	protected static function vanished( string $dir ): bool {
		return Cache_Ops::vanished( $dir );
	}

	/** Per-user transient carrying a purge that kept pages to the next admin screen. */
	public const KEPT_NOTICE_KEY = 'xspeed_purge_kept_';

	/** @see Cache_Ops::report_kept_pages() */
	public static function report_kept_pages( string $cause, int $removed ): void {
		Cache_Ops::report_kept_pages( $cause, $removed );
	}

	/**
	 * Drop a "silence is golden" index.php into a directory so apaches/nginx
	 * with directory listing enabled don't expose cache contents.
	 */
	public static function write_silence( $dir ) {
		$file = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents -- WP_Filesystem requires admin context for credentials; cache dir setup may run during a frontend page render.
			file_put_contents( $file, "<?php\n// Silence is golden.\n" );
		}
	}

	/** @see Cache_Ops::get_stats_option() */
	public static function get_stats_option(): array {
		return Cache_Ops::get_stats_option();
	}

	/** @see Cache_Ops::update_stats() */
	public static function update_stats( array $stats ) {
		return Cache_Ops::update_stats( $stats );
	}

	/** @see Cache_Ops::static_hits_uncounted_reason() */
	public static function static_hits_uncounted_reason(): string {
		return Cache_Ops::static_hits_uncounted_reason();
	}

	/** Per-request answer of static_hits_uncounted_reason(). */
	protected static $static_hits_reason = null;

	/** @see Cache_Ops::forget_static_hits_reason() */
	public static function forget_static_hits_reason(): void {
		Cache_Ops::forget_static_hits_reason();
	}

	/** @see Cache_Ops::compute_static_hits_uncounted_reason() */
	protected static function compute_static_hits_uncounted_reason(): string {
		return Cache_Ops::compute_static_hits_uncounted_reason();
	}

	/** @see Cache_Ops::get_stats() */
	public static function get_stats() {
		return Cache_Ops::get_stats();
	}

	/** @see Cache_Ops::not_serving_reason() */
	protected static function not_serving_reason(): ?string {
		return Cache_Ops::not_serving_reason();
	}

	/**
	 * Whether the current request should be kept OUT of the cache hit/miss
	 * ratio: a genuine 404, or a known bot / scanner. Runs at template_redirect
	 * time, so is_404() is resolved. (#118)
	 */
	private static function miss_is_excluded(): bool {
		if ( function_exists( 'is_404' ) && is_404() ) {
			return true;
		}
		// A marked request is ours whatever its UA says: a renamed warmer,
		// or a probe that has to send a browser's UA.
		if ( Self_Traffic::request_is_marked() ) {
			return true;
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) )
			: '';
		return Hit_Counter::is_bot_ua( $ua );
	}

	/** @see Cache_Ops::edge_cache_detected() */
	protected static function edge_cache_detected(): bool {
		return Cache_Ops::edge_cache_detected();
	}

	/** @see Cache_Ops::toggle() */
	public static function toggle( $enable, bool $consented = true ) {
		return Cache_Ops::toggle( $enable, $consented );
	}

	/** @see Cache_Ops::page_cache_fingerprint() */
	protected static function page_cache_fingerprint(): string {
		return Cache_Ops::page_cache_fingerprint();
	}

	/** @see Cache_Ops::toggle_unlocked() */
	protected static function toggle_unlocked( bool $enable, bool $consented = true ) {
		return Cache_Ops::toggle_unlocked( $enable, $consented );
	}

	/** @see Cache_Ops::page_cache_lock() */
	protected static function page_cache_lock() {
		return Cache_Ops::page_cache_lock();
	}

	/** @see Cache_Ops::blocked_toggle_state() */
	protected static function blocked_toggle_state( string $reason ): array {
		return Cache_Ops::blocked_toggle_state( $reason );
	}

	/** @see Cache_Ops::manual_wp_cache_snippet() */
	public static function manual_wp_cache_snippet(): ?string {
		return Cache_Ops::manual_wp_cache_snippet();
	}

	/** @see Cache_Ops::page_cache_operational() */
	public static function page_cache_operational(): bool {
		return Cache_Ops::page_cache_operational();
	}

	/** @see Cache_Ops::rollback_page_cache_artifacts() */
	protected static function rollback_page_cache_artifacts( string $dropin_path, ?string $dropin_before, ?string $dropin_written, string $config_path, ?string $config_before, ?string $config_written ): void {
		Cache_Ops::rollback_page_cache_artifacts( $dropin_path, $dropin_before, $dropin_written, $config_path, $config_before, $config_written );
	}

	/** @see Cache_Ops::wp_config_writable() */
	protected static function wp_config_writable() {
		return Cache_Ops::wp_config_writable();
	}

	/** @see Cache_Ops::hits_log_dir() */
	public static function hits_log_dir(): string {
		return Cache_Ops::hits_log_dir();
	}

	/** @see Cache_Ops::hits_log_path() */
	public static function hits_log_path(): string {
		return Cache_Ops::hits_log_path();
	}

	/**
	 * Sync the drop-in's mobile-bucket flag file with the `mobile_separate`
	 * setting. The drop-in (advanced-cache.php) runs before WordPress loads,
	 * so it can't read the option — instead it checks for a zero-byte
	 * `.mobile-separate` marker next to the cache files. When the setting is
	 * on we touch the marker; when off we remove it. The drop-in's cache_key
	 * computation keys off the marker's presence so its '|m'/'|d' device
	 * bucket stays in lockstep with Cache::cache_key().
	 *
	 * Without this, turning on mobile_separate made Cache::store() write keys
	 * with a '|d'/'|m' suffix the drop-in never reproduced — so the drop-in's
	 * file_exists() always missed, every HIT fell through to a full WP boot,
	 * and the fast pre-WP path was silently dead.
	 *
	 * @param bool|null $enabled Force a state; null reads the current setting.
	 */
	/**
	 * Write the subdirectory-multisite path list the drop-in needs to work
	 * out which blog a request belongs to.
	 *
	 * The drop-in runs before WordPress, so it cannot call is_multisite()
	 * or get_blog_details(). It can only see REQUEST_URI — so we persist the
	 * network's blog paths (one per line, longest first) next to the cache
	 * files, exactly as sync_mobile_flag() persists the device flag. The
	 * drop-in prefix-matches the URI against that list to pick the same
	 * bucket Cache::current_host_dir() picks. (#6)
	 *
	 * No file is written for a single site or a subdomain network — there
	 * the host alone identifies the blog and the bucket carries no prefix.
	 */
	public static function sync_site_paths(): void {
		$file = XSPEED_CACHE_DIR . '/.site-paths';

		$needed = function_exists( 'is_multisite' ) && is_multisite()
			&& ( ! function_exists( 'is_subdomain_install' ) || ! is_subdomain_install() );

		if ( ! $needed ) {
			if ( file_exists( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- plain marker removal; non-fatal.
				@unlink( $file );
			}
			return;
		}

		if ( ! function_exists( 'get_sites' ) ) {
			return;
		}

		$paths = array();
		foreach ( get_sites( array( 'number' => 0 ) ) as $site ) {
			$prefix = self::path_prefix_segment( (string) $site->path );
			if ( '' !== $prefix ) {
				// Store the raw path so the drop-in can prefix-match a URI,
				// alongside the segment it maps to.
				$paths[ trim( (string) $site->path, '/' ) ] = $prefix;
			}
		}

		if ( empty( $paths ) ) {
			if ( file_exists( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
				@unlink( $file );
			}
			return;
		}

		// Longest path first so /a/b wins over /a.
		uksort(
			$paths,
			static function ( $x, $y ) {
				return strlen( (string) $y ) <=> strlen( (string) $x );
			}
		);

		$lines = array();
		foreach ( $paths as $raw => $segment ) {
			$lines[] = $raw . '|' . $segment;
		}

		if ( ! is_dir( XSPEED_CACHE_DIR ) && ! wp_mkdir_p( XSPEED_CACHE_DIR ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents -- read by the pre-WP drop-in; WP_Filesystem needs admin credentials unavailable here.
		file_put_contents( $file, implode( "\n", $lines ), LOCK_EX );
	}

	/**
	 * Compile `ignored_query_params` into a regex the DROP-IN can use.
	 *
	 * Tracking traffic was cached but never served fast. should_cache()
	 * learned to allow `?utm_source=…` through and cache_key() strips the
	 * query, so `/post` and `/post?utm_source=x` share one entry — but the
	 * drop-in still bailed on ANY query string, so every visitor from an
	 * email or ad campaign paid a full WordPress boot to be handed a file
	 * that was already on disk. On a marketing site that is most of the
	 * paid traffic taking the slowest path. (#13)
	 *
	 * The drop-in runs before WordPress, so it cannot read the option or
	 * call Glob_Matcher. It gets a precompiled alternation instead, written
	 * next to the cache files exactly as sync_mobile_flag() writes the
	 * device flag. Regenerated whenever cache settings are saved.
	 *
	 * Only the KEYS matter: a param whose name is on the list contributes
	 * nothing to the response, so the entry keyed without it is correct.
	 * Anything not on the list means the drop-in must stand down and let
	 * PHP decide — the file is deleted rather than left stale when the
	 * list is empty, so a missing sidecar always fails safe.
	 */
	public static function sync_query_allowlist(): void {
		$file = XSPEED_CACHE_DIR . '/.ignored-query-params';

		/*
		 * Stored read, not Settings_Manager::get() — this runs from boot(),
		 * before translation is legal (see stored_cache_opts()).
		 *
		 * A raw read applies no schema defaults, and this field's default is a
		 * long tracking-parameter list, NOT empty. Falling back to array()
		 * would strip that whole allow-list from the drop-in on any install
		 * that has never saved the Cache panel. So fall back to the schema's
		 * own default, read from the module without building its labels.
		 */
		$opts    = self::stored_cache_opts();
		$ignored = is_array( $opts['ignored_query_params'] ?? null )
			? $opts['ignored_query_params']
			: \XSpeed\Modules\Cache\CacheModule::default_ignored_query_params();

		$parts = array();
		foreach ( $ignored as $pattern ) {
			$pattern = trim( (string) $pattern );
			if ( '' === $pattern ) {
				continue;
			}
			if ( '~' === $pattern[0] ) {
				// Raw regex, PHP-side dialect. Keep it — unlike a server
				// config, the drop-in runs the same PCRE engine, so the
				// pattern behaves identically. Anchored below with the rest.
				$body = substr( $pattern, 1 );
				if ( '' !== $body && false !== @preg_match( '#^(?:' . $body . ')$#', '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a malformed user pattern must be dropped, not fatal.
					$parts[] = $body;
				}
				continue;
			}
			// Glob semantics, same as Glob_Matcher: * is any run, ? is one.
			$esc     = preg_quote( $pattern, '#' );
			$esc     = str_replace( array( '\*', '\?' ), array( '.*', '.' ), $esc );
			$parts[] = $esc;
		}

		if ( empty( $parts ) ) {
			if ( file_exists( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- plain marker removal; non-fatal.
				@unlink( $file );
			}
			return;
		}

		if ( ! is_dir( XSPEED_CACHE_DIR ) && ! wp_mkdir_p( XSPEED_CACHE_DIR ) ) {
			return;
		}

		// The drop-in anchors this as `^…$`, so the lookahead refuses the
		// never-ignored names whole, whatever entry would have matched them.
		$never   = implode( '|', array_map( static fn ( $p ) => preg_quote( $p, '#' ), self::NEVER_IGNORED_QUERY_PARAMS ) );
		$payload = '(?!(?:' . $never . ')$)(?:' . implode( '|', array_unique( $parts ) ) . ')';

		// Only write when the value actually changed. This runs from
		// reconcile_mobile_separate() on CacheModule::boot(), so an
		// unconditional write cost a file write and an exclusive lock on every
		// request that boots WordPress — every MISS, every BYPASS, every admin
		// screen, every REST call. sync_mobile_flag() below is the model: it
		// touches the marker only when the setting flips.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- our own sidecar; an unreadable file falls through to the write below.
		if ( is_readable( $file ) && (string) @file_get_contents( $file ) === $payload ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents -- read by the pre-WP drop-in; WP_Filesystem needs admin credentials unavailable here.
		file_put_contents( $file, $payload, LOCK_EX );
	}

	/**
	 * CacheModule's STORED settings, read straight from the option.
	 *
	 * `Settings_Manager::get( 'cache' )` builds CacheModule's settings schema,
	 * whose labels are declared through `__()`. The reconcile chain below runs
	 * from `CacheModule::boot()` on `plugins_loaded` — before
	 * `after_setup_theme`, the point WordPress 6.7+ treats as safe to
	 * translate — so going through the schema there fires
	 * `_load_textdomain_just_in_time` on every request AND resolves the labels
	 * against a domain that is not loaded yet.
	 *
	 * The callers here need stored values, not schema metadata, so a raw read
	 * is equivalent. It applies NO defaults or coercion: read each key with a
	 * fallback matching the schema's own default.
	 *
	 * The device split is the exception: an add-on can hold it on
	 * (`xspeed_setting_managed`), and the serve path, the drop-in flags and
	 * the reconcile must split exactly when get() says the site does.
	 *
	 * @return array<string,mixed>
	 */
	protected static function stored_cache_opts(): array {
		$stored = get_option( Settings_Manager::OPTION_PREFIX . 'cache', array() );
		$stored = is_array( $stored ) ? $stored : array();
		return Settings_Manager::with_managed( 'cache', $stored, array( 'mobile_separate', 'tablet_separate' ) );
	}

	/**
	 * Strict truthiness for the LiteSpeed Static Fast Path opt-in.
	 *
	 * On non-LiteSpeed servers the key is out of the schema and carried by
	 * preserved_keys(), so a REST/MCP write lands VERBATIM — QA on #513
	 * stored the string "false" on Apache and the fast path installed
	 * itself the moment the site moved to LiteSpeed, because
	 * empty("false") is false. Only an explicit, unambiguous "yes" may
	 * enable a path that trades away hit tagging; any other value —
	 * "false", "no", arbitrary junk — stays OFF, which is the default the
	 * user never left.
	 */
	protected static function litespeed_optin_enabled( $value ): bool {
		if ( true === $value || 1 === $value ) {
			return true;
		}
		return is_string( $value )
			&& in_array( strtolower( trim( $value ) ), array( '1', 'true', 'on', 'yes' ), true );
	}

	public static function sync_mobile_flag( $enabled = null ): void {
		$stored = self::stored_cache_opts();
		if ( null === $enabled ) {
			$enabled = ! empty( $stored['mobile_separate'] );
		}
		$dir = XSPEED_CACHE_DIR;
		// The tablet flag only ever sits beside the phone flag: tablets get
		// a copy of their own only on top of the phone split.
		self::sync_flag_file( $dir, $dir . '/' . Cache_Devices::TABLET_FLAG, $enabled && ! empty( $stored['tablet_separate'] ) );
		self::sync_flag_file( $dir, $dir . '/' . Cache_Devices::MOBILE_FLAG, (bool) $enabled );
	}

	/** Create or remove one zero-byte marker the drop-in reads. */
	private static function sync_flag_file( string $dir, string $flag, bool $wanted ): void {
		if ( $wanted ) {
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				return;
			}
			if ( ! file_exists( $flag ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.PHP.NoSilencedErrors.Discouraged -- read by the pre-WP drop-in via file_exists(); must be a plain marker, not WP_Filesystem.
				@touch( $flag );
			}
			return;
		}
		if ( file_exists( $flag ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- plain marker removal; non-fatal.
			@unlink( $flag );
		}
	}

	/**
	 * Keep the drop-in's `.cache-markdown` flag in step with the
	 * `cache_markdown` setting. The drop-in runs before WordPress loads and
	 * cannot read the option, so this marker is how it knows to serve a
	 * Markdown request from its `|md` entry rather than fall through.
	 *
	 * @param bool|null $enabled Force a state; null reads the stored setting.
	 */
	public static function sync_markdown_flag( $enabled = null ): void {
		if ( null === $enabled ) {
			$stored  = self::stored_cache_opts();
			$enabled = ! empty( $stored['cache_markdown'] );
		}
		$dir  = XSPEED_CACHE_DIR;
		$flag = $dir . '/.cache-markdown';
		if ( $enabled ) {
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				return;
			}
			if ( ! file_exists( $flag ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.PHP.NoSilencedErrors.Discouraged -- read by the pre-WP drop-in via file_exists(); must be a plain marker, not WP_Filesystem.
				@touch( $flag );
			}
			return;
		}
		if ( file_exists( $flag ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- plain marker removal; non-fatal.
			@unlink( $flag );
		}
	}

	/**
	 * Write / remove the `.maintenance-active` sentinel next to the cache
	 * files. The pre-WP drop-in checks for this marker and bails when present,
	 * so a page cached while the site was live is NOT served during
	 * maintenance / coming-soon mode — WordPress loads and renders the
	 * maintenance screen instead. The Pro Maintenance-Cache module drives this
	 * on the maintenance on/off transition. (FBS-82409 B1)
	 *
	 * @param bool $active True to arm the sentinel (entering maintenance),
	 *                     false to clear it (site recovered).
	 */
	public static function sync_maintenance_flag( bool $active ): void {
		$dir  = XSPEED_CACHE_DIR;
		$flag = $dir . '/.maintenance-active';
		if ( $active ) {
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				return;
			}
			if ( ! file_exists( $flag ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.PHP.NoSilencedErrors.Discouraged -- read by the pre-WP drop-in via file_exists(); must be a plain marker, not WP_Filesystem.
				@touch( $flag );
			}
			return;
		}
		if ( file_exists( $flag ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- plain marker removal; non-fatal.
			@unlink( $flag );
		}
	}

	/**
	 * The flag the drop-in requires before it serves anything (#597).
	 *
	 * Its name carries ABSPATH, so a copy of the site at another path does
	 * not inherit it. The drop-in removes it on a request where WordPress
	 * loaded and xSpeed did not, which is how a database restore that left
	 * the plugin inactive stops the old pages being served.
	 */
	public static function active_flag_path(): string {
		return WP_CONTENT_DIR . '/cache/xspeed/.active-' . md5( ABSPATH );
	}

	/**
	 * The marker the drop-in leaves when it removes the active flag because
	 * xSpeed was off. The cache was not purged while it was off.
	 */
	public static function stale_marker_path(): string {
		return WP_CONTENT_DIR . '/cache/xspeed/.stale-' . md5( ABSPATH );
	}

	/**
	 * Write the drop-in's active flag when it is missing.
	 *
	 * Runs on every request that boots the plugin with the page cache on, so
	 * the cost when the flag exists is one file_exists(). The drop-in may
	 * have removed it on a request where the plugin was off (a database
	 * restore, recovery mode), and the next request that boots puts it back.
	 * The flag holds the plugin's basename, which the drop-in compares with
	 * the stored active_plugins list.
	 */
	public static function sync_active_flag(): void {
		$flag = self::active_flag_path();
		if ( file_exists( $flag ) ) {
			return;
		}
		$dir = dirname( $flag );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return;
		}
		// The drop-in found xSpeed off, so nothing purged a page while its
		// post changed, and a restore may have replaced every post. Empty
		// the cache before serving from it again.
		$stale = self::stale_marker_path();
		if ( file_exists( $stale ) ) {
			self::purge_all( 'xspeed was off' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- plain marker removal; non-fatal.
			@unlink( $stale );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- read by the pre-WP drop-in; must be a plain file, not WP_Filesystem.
		@file_put_contents( $flag, basename( dirname( XSPEED_FILE ) ) . '/' . basename( XSPEED_FILE ) );
	}

	/** @see Cache_Ops::clear_active_flag() */
	public static function clear_active_flag(): void {
		Cache_Ops::clear_active_flag();
	}

	/**
	 * Reconcile every mobile_separate-dependent artifact to the current
	 * setting. Called on boot and whenever the cache settings are saved, so
	 * flipping mobile_separate at runtime can't leave the install in a
	 * half-converted state.
	 *
	 * Three things must agree with the setting:
	 *   1. the drop-in's `.mobile-separate` flag (sync_mobile_flag()),
	 *   2. the device-blind server rewrite — present only when OFF
	 *      (static_rewrite_allowed()),
	 *   3. the now-stale static-cache tree + page cache, which were keyed
	 *      under the old scheme and would serve wrong-device HTML.
	 *
	 * No-ops when the cache is disabled — there's nothing installed to
	 * reconcile, and toggle() handles install/teardown itself.
	 */
	public static function reconcile_mobile_separate(): void {
		self::sync_mobile_flag();
		self::sync_markdown_flag();
		if ( defined( 'XSPEED_CACHE_DIR' ) ) {
			// Keep the drop-in's view of the network's blog paths current — a
			// site added or removed changes which bucket its URLs belong to. (#6)
			self::sync_site_paths();
			// Keep the drop-in's copy of the query allow-list current — a param
			// added in settings must reach the fast path too. (#13)
			self::sync_query_allowlist();
		}

		// The rewrite/static reconciliation below needs the plugin's path
		// constants. They're absent in early-boot / unit-test contexts where
		// only the drop-in flag matters — bail to the flag-only behavior then.
		if ( ! defined( 'XSPEED_CACHE_STATIC_DIR' ) ) {
			return;
		}

		// Only touch the rewrite + caches when caching is actually on.
		$opts = get_option( 'xspeed_options', array() );
		if ( empty( $opts['cache_enabled'] ) ) {
			return;
		}

		$rewrite_present = self::rewrite_installed();
		$rewrite_wanted  = self::static_rewrite_allowed();

		// Did the thing that actually invalidates cache KEYS change?
		// mobile_separate buckets entries as |d / |m, so flipping it makes
		// stored entries mis-bucketed and they must go. A rewrite-state
		// mismatch from anything else (e.g. mod_headers detection, a hand-
		// edited .htaccess) changes no key at all — the same files are still
		// valid, they're just served by PHP instead of by the web server.
		// Purging there is what let one WP-CLI call wipe the whole cache on
		// every bootstrap. (#138)
		//
		// Read the setting from the SAME place static_rewrite_allowed() and
		// sync_mobile_flag() do — the cache module's settings, not the
		// top-level xspeed_options — or this marker would track a key that
		// never changes and a real flip would go unnoticed.
		// Stored read — this runs from boot(); see stored_cache_opts().
		$cache_opts     = self::stored_cache_opts();
		$mobile_now     = ! empty( $cache_opts['mobile_separate'] );
		$mobile_last    = get_option( 'xspeed_last_mobile_separate', null );
		$mobile_flipped = ( null !== $mobile_last && (bool) (int) $mobile_last !== $mobile_now );

		if ( (string) (int) $mobile_now !== (string) $mobile_last ) {
			update_option( 'xspeed_last_mobile_separate', $mobile_now ? '1' : '0', false );
		}

		// The tablet copy, tracked the same way. Its state names both the
		// split and what tablets are built as: a tablet entry built as the
		// desktop page is wrong once tablets are to get the phone page.
		// Nothing changes for a site that never turned tablets on: no option
		// is written and nothing is purged until the first flip.
		$tablet_now     = Cache_Devices::tablet_split( $cache_opts ) ? 't:' . Cache_Devices::tablet_renders_as( $cache_opts ) : '0';
		$tablet_last    = get_option( 'xspeed_last_tablet_split', null );
		$tablet_flipped = ( null === $tablet_last ? '0' : (string) $tablet_last ) !== $tablet_now;
		if ( $tablet_flipped ) {
			update_option( 'xspeed_last_tablet_split', $tablet_now, false );
		}

		if ( $rewrite_present === $rewrite_wanted ) {
			// The rewrite never changes with the tablet copy: tablets are
			// split only on top of the phone split, which already keeps it
			// off. So a tablet flip purges here.
			if ( $tablet_flipped ) {
				self::purge_all( 'tablet_separate changed' );
			}
			// Already consistent — nothing flipped, leave caches intact so a
			// plain settings save (e.g. expiry change) doesn't blow the cache.
			return;
		}

		// Bring the rewrite into line with what this server actually supports.
		if ( $rewrite_wanted ) {
			self::install_rewrite();
		} else {
			self::remove_rewrite();
		}

		// Only discard cache contents when the device bucketing changed.
		if ( $mobile_flipped ) {
			self::purge_all( 'mobile_separate changed' );
		} elseif ( $tablet_flipped ) {
			self::purge_all( 'tablet_separate changed' );
		}
	}

	/**
	 * Whether the server-level static-rewrite fast path may be used.
	 *
	 * The rewrite serves `{host}{path}/index.html` straight from the web
	 * server, keyed only by host + path — it has no way to run our PHP
	 * device detection, so it can't tell mobile from desktop. When
	 * `mobile_separate` is on, a single static file would be shared across
	 * devices and whoever primed it wins (mobile visitors could get desktop
	 * HTML, or vice-versa). Rather than duplicate a wp_is_mobile()-equivalent
	 * UA matcher into .htaccess AND the nginx snippet (three copies that
	 * would inevitably drift), we simply DON'T engage the static rewrite when
	 * mobile_separate is on. Requests then fall through to the PHP drop-in,
	 * which buckets correctly — a small TTFB cost (~85ms vs ~30ms) paid only
	 * on mobile-separate sites, in exchange for guaranteed correctness.
	 *
	 * LiteSpeed exclusion (2026-06-16): on LiteSpeed — OpenLiteSpeed in
	 * particular — `.htaccess` CAN run our RewriteRule to serve the static
	 * file, but its `.htaccess` engine ignores `mod_headers`, so we cannot
	 * stamp the served response with `X-XSpeed-Cache: HIT`, AND there is no
	 * `.htaccess` equivalent of nginx's per-location `access_log` to record
	 * the hit. The result was a cache that worked but was invisible: no HIT
	 * header and a hit-ratio frozen near 0%. Every OTHER server gives the
	 * user a visible HIT header + a counted hit (nginx via add_header +
	 * access_log in its snippet; Apache via the `<IfModule mod_headers.c>`
	 * block in rewrite_block_lines(), WHEN that module is loaded — when it is
	 * not, Apache takes this same drop-in fallback). To keep LiteSpeed
	 * CONSISTENT with the rest, we route its hits
	 * through the PHP drop-in instead — the drop-in emits
	 * `X-XSpeed-Cache: HIT (php)` and calls Hit_Counter inline, exactly the
	 * observable behavior the other servers get. The cost is the drop-in's
	 * ~30ms TTFB vs the static path's ~10ms, paid only on LiteSpeed; in
	 * exchange the dashboard hit-ratio and the response header finally tell
	 * the truth there. (Apache keeps the static fast path — it honors the
	 * header.) See maybe_emit_lscache_headers() for the paired LSCache
	 * stand-down that stops LiteSpeed's own module from shadowing the
	 * drop-in.
	 *
	 * Opt-in (#509): `litespeed_static_rewrite` re-enables the fast path on
	 * LiteSpeed for users who value raw TTFB over hit accounting. The trade
	 * is stated in the setting's copy: statically served hits carry no
	 * X-XSpeed-Cache header and are not counted (LiteSpeed logs the
	 * original request line, so even the access-log scan cannot see
	 * them — see Hit_Counter::collect_server_log_hits()). The drop-in
	 * default above stays — nobody is surprised into an unverifiable cache.
	 */
	public static function static_rewrite_allowed(): bool {
		// Stored read — reached from boot(); see stored_cache_opts().
		$opts = self::stored_cache_opts();
		// LiteSpeed: drop-in serves hits (visible + counted) unless the user
		// explicitly opted into the static fast path — see docblock.
		if ( Server::LITESPEED === Server::type()
			&& ! self::litespeed_optin_enabled( $opts['litespeed_static_rewrite'] ?? false ) ) {
			return false;
		}
		// Apache without mod_headers is in EXACTLY the position LiteSpeed
		// is in above: it can run the RewriteRule and serve the static
		// file, but it cannot stamp `X-XSpeed-Cache` on the response, so
		// the hit is invisible to the user and uncountable by
		// Hit_Counter. The docblock above used to assert Apache "honors
		// mod_headers" and left it on the fast path unconditionally —
		// true only when the module is actually loaded. Fall back to the
		// drop-in when it isn't, trading ~10ms of TTFB for a hit that
		// shows up in the header and the ratio. (Field report: hit ratio
		// pinned at 0% on a working Apache cache.)
		if ( Server::APACHE === Server::type() && ! Server::apache_has_mod_headers() ) {
			return false;
		}
		return empty( $opts['mobile_separate'] );
	}

	/** @see Cache_Ops::qualify_rewrite_probe() */
	public static function qualify_rewrite_probe( array $probe ): array {
		return Cache_Ops::qualify_rewrite_probe( $probe );
	}

	/** @see Cache_Ops::block_reason_text() */
	public static function block_reason_text( string $code ): string {
		return Cache_Ops::block_reason_text( $code );
	}

	/** @see Cache_Ops::static_rewrite_block_reason() */
	public static function static_rewrite_block_reason(): string {
		return Cache_Ops::static_rewrite_block_reason();
	}

	/** @see Cache_Ops::mobile_separate_needs_review() */
	public static function mobile_separate_needs_review(): bool {
		return Cache_Ops::mobile_separate_needs_review();
	}

	/** @see Cache_Ops::clear_mobile_separate_review() */
	public static function clear_mobile_separate_review(): void {
		Cache_Ops::clear_mobile_separate_review();
	}

	/** @see Cache_Ops::probe_mobile_equality() */
	public static function probe_mobile_equality(): array {
		return Cache_Ops::probe_mobile_equality();
	}

	/** @see Cache_Ops::normalize_html_for_diff() */
	public static function normalize_html_for_diff( string $html ): string {
		return Cache_Ops::normalize_html_for_diff( $html );
	}

	/** @see Cache_Ops::ensure_hits_log_file() */
	public static function ensure_hits_log_file(): bool {
		return Cache_Ops::ensure_hits_log_file();
	}

	/** @see Cache_Ops::nginx_snippet() */
	public static function nginx_snippet(): ?string {
		return Cache_Ops::nginx_snippet();
	}

	/** @see Cache_Ops::full_nginx_server_block() */
	public static function full_nginx_server_block(): ?string {
		return Cache_Ops::full_nginx_server_block();
	}

	/**
	 * Tell LiteSpeed's LSCache module to stand down on the cache-miss
	 * render path.
	 *
	 * History: this method used to emit X-LiteSpeed-Cache-Control:
	 * public,max-age=N + X-LiteSpeed-Tag, handing caching to the server's
	 * LSCache store. That delegation backfired — once LSCache cached a
	 * page it served every subsequent request from its OWN store and
	 * intercepted the request before our site-root .htaccess static
	 * rewrite could run. Net effect on LiteSpeed hosts: no X-XSpeed-Cache
	 * header, our static-cache tree never served, the HIT log never
	 * written (hit ratio frozen at 0%), and the Health probe reporting a
	 * false "cache running on PHP fallback" because it never saw an
	 * xSpeed-served response.
	 *
	 * xSpeed now owns the cache on LiteSpeed exactly as it does on Apache:
	 * our `.htaccess` mod_rewrite block serves hits straight from the
	 * static-cache tree (with the X-XSpeed-Cache header + access-log HIT
	 * accounting), and PHP/the drop-in is the fallback. To guarantee
	 * LSCache doesn't shadow that with its own copy — some LiteSpeed
	 * configs cache by default — we send an explicit `no-cache` control so
	 * the server defers to our rewrite. Skipped while the LiteSpeed Cache
	 * plugin's page cache may be on: it owns its own header policy then,
	 * and enabling ours is refused while its page cache is on (#653). With
	 * its page cache provably off, xSpeed owns the cache exactly as when
	 * the plugin is absent, so the stand-down is sent.
	 */
	public static function maybe_emit_lscache_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		if ( Server::LITESPEED !== Server::type() ) {
			return;
		}
		// is_plugin_active() lives in wp-admin/includes/plugin.php which
		// isn't auto-loaded on front-end requests. Use the option layer
		// directly to avoid pulling in admin code from a render path.
		$active = (array) get_option( 'active_plugins', array() );
		if ( in_array( 'litespeed-cache/litespeed-cache.php', $active, true )
			&& false !== Cache_Plugin_Catalog::litespeed_page_cache_state() ) {
			return;
		}

		// Explicitly opt this response OUT of LSCache so the server can't
		// shadow our static-rewrite cache with its own internal copy.
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
	}

	/** @see Cache_Ops::restore_dropin_if_enabled() */
	public static function restore_dropin_if_enabled(): bool {
		return Cache_Ops::restore_dropin_if_enabled();
	}

	/** @see Cache_Ops::auto_heal() */
	public static function auto_heal(): void {
		Cache_Ops::auto_heal();
	}

	/**
	 * Keep the generic bypass cookie in sync with PHP's caching verdict.
	 *
	 * The server config tests exactly one cookie name (Server_Rules::
	 * BYPASS_COOKIE) forever, and PHP decides what that name means. Adding
	 * a new excluded cookie therefore needs no config change and no nginx
	 * reload — the reason this exists.
	 *
	 * Session cookie (expiry 0) so it dies with the browser session, and
	 * deliberately NOT HttpOnly-sensitive: it carries no identity, only the
	 * boolean "don't serve this visitor a shared cached page".
	 *
	 * Honest limit: this can only ever help a visitor PHP has already seen
	 * once. A bot's first request to a warm page never reaches PHP, which
	 * is why user-agent rules are still written into the server config
	 * rather than relying on this.
	 *
	 * @param bool $bypass Whether this visitor must skip the cache.
	 */
	private static function sync_bypass_cookie( bool $bypass ): void {
		if ( headers_sent() ) {
			return;
		}

		$name = Server_Rules::BYPASS_COOKIE;
		$ours = self::bypass_cookie_is_ours();

		// Another plugin's cookie under the shared name. Never overwrite it
		// and never expire it: it is that plugin's instruction, not our
		// record. (#941)
		if ( false === $ours ) {
			return;
		}

		// Only touch the header when the state actually changes — a
		// Set-Cookie on every request would make the response uncacheable
		// for intermediary caches and add noise to every hit.
		$has = true === $ours;
		if ( $bypass === $has ) {
			return;
		}

		$path   = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';

		if ( $bypass ) {
			setcookie( $name, self::BYPASS_COOKIE_VALUE, 0, $path, (string) $domain, is_ssl(), false );
			$_COOKIE[ $name ] = self::BYPASS_COOKIE_VALUE;
		} else {
			setcookie( $name, '', time() - 3600, $path, (string) $domain, is_ssl(), false );
			unset( $_COOKIE[ $name ] );
		}
	}

	/**
	 * The value xSpeed writes into the shared bypass cookie, so a later
	 * request can tell our record from another plugin's instruction. Older
	 * versions wrote `1`; a visitor still holding that is treated as
	 * someone else's until the session cookie ends. (#941)
	 */
	public const BYPASS_COOKIE_VALUE = 'xspeed';

	/**
	 * Whose bypass cookie this request carries: true for ours, false for
	 * another plugin's, null when there is none.
	 *
	 * Only the exact value is ours. Sanitizing first would trim `xspeed `
	 * into our value, expire the other plugin's cookie and serve the cached
	 * page. (#950)
	 */
	private static function bypass_cookie_is_ours(): ?bool {
		$name = Server_Rules::BYPASS_COOKIE;
		if ( ! isset( $_COOKIE[ $name ] ) ) {
			return null;
		}
		// A strict comparison with our constant: nothing is stored or printed,
		// and slashes cannot turn another value into ours.
		return self::BYPASS_COOKIE_VALUE === $_COOKIE[ $name ];
	}

	/** Whether the request carries the shared bypass cookie set by someone else. */
	public static function has_foreign_bypass_cookie(): bool {
		return false === self::bypass_cookie_is_ours();
	}

	/** @see Cache_Ops::rewrite_block_lines() */
	public static function rewrite_block_lines(): array {
		return Cache_Ops::rewrite_block_lines();
	}

	/** @see Cache_Ops::recheck_static_rewrite() */
	public static function recheck_static_rewrite(): array {
		return Cache_Ops::recheck_static_rewrite();
	}

	/** @see Cache_Ops::probe_static_rewrite() */
	public static function probe_static_rewrite( bool $allow_probe = false ): array {
		return Cache_Ops::probe_static_rewrite( $allow_probe );
	}

	public static function rewrite_installed(): bool {
		$htaccess = ABSPATH . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			return false;
		}
		$existing = @file_get_contents( $htaccess ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_string( $existing ) ) {
			return false;
		}
		return false !== strpos( $existing, '# BEGIN xSpeed Static Cache' );
	}

	/** @see Cache_Ops::install_rewrite() */
	public static function install_rewrite(): bool {
		return Cache_Ops::install_rewrite();
	}

	/** @see Cache_Ops::refresh_rewrite_if_installed() */
	public static function refresh_rewrite_if_installed(): bool {
		return Cache_Ops::refresh_rewrite_if_installed();
	}

	public static function remove_rewrite(): bool {
		$htaccess = ABSPATH . '.htaccess';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- See install_rewrite() rationale.
		if ( ! file_exists( $htaccess ) || ! is_writable( $htaccess ) ) {
			return false;
		}
		$existing = @file_get_contents( $htaccess ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $existing ) {
			return false;
		}
		$cleaned = self::strip_marker_block( $existing, 'xSpeed Static Cache' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents, PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- See install_rewrite() rationale.
		return false !== file_put_contents( $htaccess, $cleaned, LOCK_EX );
	}

	/**
	 * Strip a `# BEGIN <marker>` ... `# END <marker>` block from a
	 * .htaccess-style file, including any blank line that immediately
	 * follows it. Idempotent — returns the input unchanged if the
	 * marker isn't present.
	 */
	protected static function strip_marker_block( string $contents, string $marker ): string {
		/*
		 * The body may not contain another BEGIN for this marker.
		 *
		 * `.*?` is non-greedy but still spans anything, so an ORPHANED
		 * `# BEGIN xSpeed Static Cache` — an END line lost to a hand edit or
		 * a partial write — paired with the END of the NEXT block and deleted
		 * everything between them. On a site where the orphan sits above
		 * `# BEGIN WordPress`, that takes WordPress's own rewrite rules with
		 * it and every permalink 404s. Refusing to cross a second BEGIN makes
		 * the orphan a no-op instead of a site-wide outage.
		 */
		$begin   = '# BEGIN ' . preg_quote( $marker, '/' ) . '\b';
		$pattern = '/' . $begin . '(?:(?!' . $begin . ').)*?# END ' . preg_quote( $marker, '/' ) . "\b[^\n]*\n?\n?/s";
		$out     = preg_replace( $pattern, '', $contents );
		return is_string( $out ) ? $out : $contents;
	}

	/** @see Cache_Ops::marker_block() */
	protected static function marker_block( string $marker, array $lines ): string {
		return Cache_Ops::marker_block( $marker, $lines );
	}

	/**
	 * Parse the `XSPEED_DROPIN_VERSION: N` stamp out of a drop-in's source.
	 * Returns 0 when absent (an un-stamped older copy reinstalls). Used to
	 * detect a stale installed drop-in vs the bundled source.
	 */
	public static function dropin_version( string $contents ): int {
		if ( preg_match( '/XSPEED_DROPIN_VERSION:\s*(\d+)/', $contents, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	/**
	 * The XSPEED_DROPIN_VERSION of the drop-in this plugin ships. A constant,
	 * not a read of the file: note_dropin_version() runs on every request the
	 * drop-in did not serve, and a file read or a transient lookup there
	 * would cost every cache MISS. DropinRuntimeStampTest holds it equal to
	 * the header in includes/advanced-cache.php.
	 */
	public const BUNDLED_DROPIN_VERSION = 22;

	/** See BUNDLED_DROPIN_VERSION. */
	public static function bundled_dropin_version(): int {
		return self::BUNDLED_DROPIN_VERSION;
	}

	/**
	 * Flag a drop-in copy that is older than the one this plugin ships.
	 *
	 * The drop-in is a copy made when caching was turned on. A plugin update
	 * replaces the plugin's own files but not that copy, so until someone
	 * loads wp-admin (where auto_heal() rewrites it) the site serves with the
	 * old logic, and nothing said so (#396, #397). This runs on `init`, which
	 * a request only reaches when the drop-in did not serve it (a MISS or a
	 * bypass), and only records: no file is written on a front-end request.
	 *
	 * A drop-in from before v21 defines no XSPEED_DROPIN_RUNNING, and neither
	 * does another plugin's. Neither is flagged: "not defined" cannot tell
	 * an old copy of ours from someone else's cache.
	 *
	 * An old running copy is flagged only while the file on disk is old too.
	 * Right after wp-admin rewrites the file, PHP can keep serving its
	 * compiled copy of the old one: OPcache rechecks the timestamp every
	 * `opcache.revalidate_freq` seconds, and opcache_invalidate() in the
	 * writing process does not reach a PHP process with an opcache of its
	 * own. Flagging then logged the warning again a second after it was
	 * fixed (QA on #523), and loading wp-admin cannot help. The file is read
	 * only on this path, after the transient check, and only its header.
	 *
	 * From that read to the log entry the request holds the lock toggle()
	 * writes the drop-in under. Without it, wp-admin could rewrite the file
	 * and clear the flag between the read and set_transient(), and the flag
	 * came back for a copy already replaced; two MISSes could also both log
	 * (review of #523). The request takes the lock only if it is free at
	 * once, and opens the file read-only: a visitor's page never waits on a
	 * toggle and never creates the file. Missing, unreadable or held, it
	 * skips, and the next MISS asks again.
	 *
	 * @param int|null $running The running copy's version; read from the
	 *                          constant when not given.
	 */
	public static function note_dropin_version( $running = null ): void {
		// `init` passes nothing; a test passes the version it wants, since a
		// constant cannot be undefined once any test has loaded the drop-in.
		if ( ! is_int( $running ) ) {
			if ( ! defined( 'XSPEED_DROPIN_RUNNING' ) ) {
				return;
			}
			$running = (int) XSPEED_DROPIN_RUNNING;
		}
		$opts = get_option( 'xspeed_options', array() );
		if ( ! is_array( $opts ) || empty( $opts['cache_enabled'] ) ) {
			return;
		}
		$bundled = self::bundled_dropin_version();
		if ( $running >= $bundled || false !== get_transient( 'xspeed_dropin_stale' ) ) {
			return;
		}
		$lock = self::try_page_cache_lock();
		if ( false === $lock ) {
			return;
		}
		try {
			// Another request may have flagged it since the look above.
			if ( self::dropin_stale_flagged() ) {
				return;
			}
			// 0 is a missing or unreadable file, someone else's, or ours caught
			// mid-write. None is an old copy that wp-admin would replace.
			$on_disk = self::installed_dropin_version();
			if ( $on_disk <= 0 || $on_disk >= $bundled ) {
				return;
			}
			set_transient(
				'xspeed_dropin_stale',
				array(
					'running' => $running,
					'bundled' => $bundled,
					'since'   => time(),
				),
				7 * DAY_IN_SECONDS
			);
			Activity_Log::record(
				'cache_dropin_stale',
				sprintf(
					/* translators: 1: running drop-in version, 2: bundled drop-in version. */
					__( 'The page cache is serving with an older copy of its drop-in (v%1$d; this version of xSpeed ships v%2$d). Loading any wp-admin page replaces it.', 'xspeed' ),
					$running,
					$bundled
				),
				Activity_Log::WARN
			);
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the lock handle.
		}
	}

	/** @see Cache_Ops::clear_dropin_stale_flag() */
	protected static function clear_dropin_stale_flag(): void {
		Cache_Ops::clear_dropin_stale_flag();
	}

	/**
	 * Whether xspeed_dropin_stale is set, asked of the store rather than of
	 * this request, which may have looked before another request set or
	 * cleared it. With a persistent object cache the transient lives there
	 * and `$force` skips the local copy. Without one it is an option, and
	 * WordPress remembers both a value and a "no such option" (`notoptions`)
	 * for the rest of the request; both are dropped so the read reaches the
	 * database. Device_Check::report() reads its token the same way.
	 */
	protected static function dropin_stale_flagged(): bool {
		$key = 'xspeed_dropin_stale';
		if ( wp_using_ext_object_cache() ) {
			return false !== wp_cache_get( $key, 'transient', true );
		}
		$names      = array( '_transient_' . $key, '_transient_timeout_' . $key );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && array_intersect_key( $notoptions, array_flip( $names ) ) ) {
			wp_cache_set( 'notoptions', array_diff_key( $notoptions, array_flip( $names ) ), 'options' );
		}
		foreach ( $names as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		return false !== get_transient( $key );
	}

	/**
	 * The page-cache lock for a front-end request, or false when it cannot be
	 * had at once. Unlike page_cache_lock() it never waits and never creates
	 * the file: it opens the one toggle() made read-only, which flock() is
	 * content with.
	 *
	 * @return resource|false
	 */
	private static function try_page_cache_lock() {
		$path = WP_CONTENT_DIR . '/.xspeed-page-cache.lock';
		if ( ! is_file( $path ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- flock requires a local handle; an unreadable file means "skip".
		$lock = @fopen( $path, 'r' );
		if ( ! is_resource( $lock ) ) {
			return false;
		}
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the lock handle.
			return false;
		}
		return $lock;
	}

	/**
	 * The XSPEED_DROPIN_VERSION in the header of the installed drop-in, 0 when
	 * there is no file, it cannot be read, or it carries no stamp. Reads the
	 * first bytes only: the stamp is on the fourth line.
	 */
	private static function installed_dropin_version(): int {
		$path = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( ! is_readable( $path ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- header read of a local file on a rare path; a failed read means "unknown".
		$head = @file_get_contents( $path, false, null, 0, 512 );
		return is_string( $head ) ? self::dropin_version( $head ) : 0;
	}

	/** The advanced-cache.php drop-in is ours. */
	public const DROPIN_XSPEED = 'xspeed';
	/** Someone else's drop-in is installed. */
	public const DROPIN_FOREIGN = 'foreign';
	/** No drop-in installed. */
	public const DROPIN_NONE = 'none';
	/** A drop-in is installed and we could not read it. */
	public const DROPIN_UNREADABLE = 'unreadable';
	/**
	 * Present but holding nothing -- empty, or whitespace only. WP Rocket
	 * truncates advanced-cache.php to 0 bytes on deactivate, and calling that
	 * FOREIGN made it a permanent blocker with no owner to ask. (#391)
	 */
	public const DROPIN_ABANDONED = 'abandoned';

	/** @see Cache_Ops::dropin_owner() */
	public static function dropin_owner(): string {
		return Cache_Ops::dropin_owner();
	}

	/** @see Cache_Ops::acquisition_blocker() */
	public static function acquisition_blocker(): ?string {
		return Cache_Ops::acquisition_blocker();
	}

	/** How xSpeed's own plugin file appears in the detector's catalog. */
	protected const PLUGIN_FILE = 'xspeed/xspeed.php';

	/** @see Cache_Ops::other_page_cache_names() */
	protected static function other_page_cache_names( array $blocker ): array {
		return Cache_Ops::other_page_cache_names( $blocker );
	}

	/** @see Cache_Ops::multiple_page_caches_message() */
	protected static function multiple_page_caches_message( array $others ): string {
		return Cache_Ops::multiple_page_caches_message( $others );
	}

	/** @see Cache_Ops::ownership_blocker_message() */
	protected static function ownership_blocker_message( string $code, string $label ): string {
		return Cache_Ops::ownership_blocker_message( $code, $label );
	}

	/** @see Cache_Ops::wp_cache_define_state() */
	public static function wp_cache_define_state(): string {
		return Cache_Ops::wp_cache_define_state();
	}

	/** @see Cache_Ops::classify_wp_cache_literal() */
	protected static function classify_wp_cache_literal( string $raw ): string {
		return Cache_Ops::classify_wp_cache_literal( $raw );
	}

	/** @see Cache_Ops::read_file() */
	protected static function read_file( string $path ): ?string {
		return Cache_Ops::read_file( $path );
	}

	/** @see Cache_Ops::install_dropin() */
	public static function install_dropin() {
		return Cache_Ops::install_dropin();
	}

	/** @see Cache_Ops::track_edge_device_keying() */
	protected static function track_edge_device_keying( bool $keyed ): void {
		Cache_Ops::track_edge_device_keying( $keyed );
	}

	/**
	 * Callable that drops a script's compiled copy. Replaced by tests only;
	 * opcache_invalidate() is a PHP internal that cannot be stubbed.
	 *
	 * @var callable|null
	 */
	protected static $opcache_invalidate = null;

	/** @see Cache_Ops::forget_compiled_dropin() */
	protected static function forget_compiled_dropin( string $target ): void {
		Cache_Ops::forget_compiled_dropin( $target );
	}

	/** @see Cache_Ops::remove_dropin() */
	public static function remove_dropin() {
		return Cache_Ops::remove_dropin();
	}

	/** @see Cache_Ops::wp_config_path() */
	public static function wp_config_path(): string {
		return Cache_Ops::wp_config_path();
	}

	/** @see Cache_Ops::can_write_wp_config() */
	public static function can_write_wp_config(): bool {
		return Cache_Ops::can_write_wp_config();
	}

	/** @see Cache_Ops::set_wp_cache_constant() */
	public static function set_wp_cache_constant( $enable ) {
		return Cache_Ops::set_wp_cache_constant( $enable );
	}

	/** @see Cache_Ops::wp_cache_receipt() */
	protected static function wp_cache_receipt(): string {
		return Cache_Ops::wp_cache_receipt();
	}

	/** @see Cache_Ops::wp_cache_define_is_ours_to_remove() */
	protected static function wp_cache_define_is_ours_to_remove( string $owner ): bool {
		return Cache_Ops::wp_cache_define_is_ours_to_remove( $owner );
	}

	/** @see Cache_Ops::wp_cache_receipt_matches_source() */
	protected static function wp_cache_receipt_matches_source( string $source ): bool {
		return Cache_Ops::wp_cache_receipt_matches_source( $source );
	}

	/**
	 * Admin-bar purge menu — a parent node plus one child per visible cache
	 * type (LiteSpeed-style), instead of a single "Purge All" link. Each
	 * child posts to the same admin-post handler with its type slug. The
	 * per-type items only appear for active/licensed modules; "Purge All"
	 * always shows and always sweeps everything. (FBS-83114)
	 *
	 * The parent node links to the settings page rather than a purge URL —
	 * clicking the top-level item used to wipe the whole cache instantly with
	 * no confirmation, which is far too destructive for a stray click. Purging
	 * stays available (and explicit) through the child items. (FBS-84068)
	 */
	public function admin_bar_purge( $wp_admin_bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$wp_admin_bar->add_node(
			array(
				'id'    => 'xspeed-purge',
				'title' => __( 'xSpeed Cache', 'xspeed' ),
				'href'  => admin_url( 'admin.php?page=' . Admin::PAGE_SLUG ),
			)
		);

		// Settings first, then the two whole-errand actions (Purge All,
		// Purge this URL), then the per-type items. The order is the one WP
		// Rocket uses, and it front-loads what people open this menu for:
		// nobody reaches for "Purge Object Cache" as often as they reach for
		// the page they are looking at.
		$wp_admin_bar->add_node(
			array(
				'id'     => 'xspeed-purge-settings',
				'parent' => 'xspeed-purge',
				'title'  => esc_html__( 'Settings', 'xspeed' ),
				'href'   => admin_url( 'admin.php?page=' . Admin::PAGE_SLUG ),
			)
		);

		$types = self::purge_types();

		// 'all' is rendered out of band so the single-URL item can sit
		// directly under it. A filter that reorders or drops it is honoured:
		// the loop below skips whatever was emitted here.
		$emitted = array();
		if ( ! empty( $types['all']['visible'] ) ) {
			$wp_admin_bar->add_node(
				array(
					'id'     => 'xspeed-purge-all',
					'parent' => 'xspeed-purge',
					'title'  => esc_html( $types['all']['label'] ),
					'href'   => self::purge_type_url( 'all' ),
				)
			);
			$emitted['all'] = true;
		}

		// Only when the current screen is about one thing — a front-end view,
		// or a published post's edit screen. On a list table or a settings
		// page there is nothing for "this" to mean, so the item stays hidden
		// rather than silently targeting the dashboard. Purge_Ui decides both
		// the label and the scope, which differ between the two contexts.
		$context = Purge_Ui::context_node();
		if ( null !== $context ) {
			$wp_admin_bar->add_node(
				array(
					'id'     => 'xspeed-purge-this-url',
					'parent' => 'xspeed-purge',
					'title'  => esc_html( $context['title'] ),
					'href'   => $context['href'],
				)
			);
		}

		foreach ( $types as $slug => $type ) {
			if ( empty( $type['visible'] ) || isset( $emitted[ $slug ] ) ) {
				continue;
			}
			$wp_admin_bar->add_node(
				array(
					'id'     => 'xspeed-purge-' . $slug,
					'parent' => 'xspeed-purge',
					'title'  => esc_html( $type['label'] ),
					'href'   => self::purge_type_url( $slug ),
				)
			);
		}
	}

	/**
	 * Nonce-protected admin-post URL for purging a single type. The nonce
	 * action is per-type so a leaked URL can't be replayed for a different
	 * scope.
	 */
	private static function purge_type_url( string $type ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=xspeed_purge&type=' . rawurlencode( $type ) ),
			'xspeed_purge_' . $type
		);
	}

	public function handle_admin_bar_purge() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'xspeed' ), 403 );
		}
		$type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'all';
		check_admin_referer( 'xspeed_purge_' . $type );
		// A site administrator's click acts for their site only. (#1081)
		if ( class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Principal' ) ) {
			\XSpeed\Modules\Mcp\Mcp_Principal::signed_in_begin();
		}

		// Only honour known types; anything else falls back to a full purge.
		if ( ! array_key_exists( $type, self::purge_types() ) ) {
			$type = 'all';
		}

		// Answer the browser BEFORE purging. "Purge All" fans out to the local
		// sweep, the object cache, CSS/edge listeners (outbound HTTP) and
		// third-party render caches, all in this one request — on a large site
		// that can outlive PHP-FPM's request_terminate_timeout, FPM kills the
		// worker mid-purge, and nginx answers the admin's click with a 502.
		// fastcgi_finish_request() exists on exactly those FPM setups: send
		// the redirect, close the connection, then keep purging in the same
		// process. Elsewhere (mod_php, CLI tests) fall back to purge-then-
		// redirect as before.
		$redirect = self::safe_purge_redirect( wp_get_referer() );
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort under safe-mode-like restrictions.
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			wp_safe_redirect( $redirect );
			fastcgi_finish_request();
			self::purge_type( $type );
			exit;
		}

		self::purge_type( $type );
		wp_safe_redirect( $redirect );
		exit;
	}

	/** @see Cache_Ops::safe_purge_redirect() */
	public static function safe_purge_redirect( $referer ): string {
		return Cache_Ops::safe_purge_redirect( $referer );
	}
}
