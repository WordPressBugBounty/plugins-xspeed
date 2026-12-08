<?php
/**
 * MCP tool registry — the single source of truth for the tools xSpeed
 * exposes to AI assistants.
 *
 * Each tool declares an MCP-style descriptor (name, description, JSON
 * Schema inputSchema) and a handler that runs against the Free engine.
 * Consumed by BOTH:
 *   - Mcp_Server (the per-site JSON-RPC endpoint at /xspeed/mcp), and
 *   - McpModule's REST tool routes (the optional hosted-broker path),
 * so the two transports can never drift.
 *
 * Handlers take an associative array of already-decoded arguments and
 * return either a plain array (serialized to JSON in the MCP result) or
 * a WP_Error (surfaced as an MCP tool error).
 *
 * The plugin adds ZERO cache logic here — every handler is a thin proxy
 * to Cache / Settings / Settings_Manager / Server / Admin / Pro_Audit /
 * Cache_Benchmark.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

use XSpeed\Cache;
use XSpeed\Server;
use XSpeed\Admin;
use XSpeed\Settings;
use XSpeed\Settings_Manager;
use XSpeed\Module_Registry;
use XSpeed\Pro_Audit;
use XSpeed\Cache_Benchmark;
use XSpeed\Tier_Registry;
use XSpeed\Database_Cleaner;

defined( 'ABSPATH' ) || exit;

final class Mcp_Tools {
	/** Pro extension contract supported by this Free build. */
	public const EXTENSION_API = 1;

	/** Raw broker tool envelope cap, enforced before JSON decoding. */
	public const MAX_TOOL_BODY_BYTES = 2 * 1024 * 1024;

	/** Valid cache purge types. */
	public const PURGE_TYPES = array( 'all', 'page', 'assets', 'object', 'rest', 'cloudflare', 'cdn' );

	/**
	 * Per-call read-only override. Null means "defer to the pairing token's
	 * scope" (the JSON-RPC path that predates OAuth). true/false is set by
	 * Mcp_Server when an OAuth access token (with its own scope) authorized
	 * the request, so a read-only OAuth grant is enforced even though the
	 * pairing token may be read-write (or absent).
	 *
	 * @var bool|null
	 */
	private static $read_only_override = null;

	/**
	 * Set the active credential's read-only state for the current request.
	 * Passing null clears the override (back to the pairing-token default).
	 *
	 * @param bool|null $read_only Whether the active credential is read-only.
	 */
	public static function set_read_only_override( ?bool $read_only ): void {
		self::$read_only_override = $read_only;
	}

	/**
	 * Whether the active MCP credential is limited to read-only tools. Uses
	 * the per-call override when set, else the pairing token's scope.
	 */
	private static function is_read_only(): bool {
		if ( null !== self::$read_only_override ) {
			return self::$read_only_override;
		}
		return Mcp_Pairing::is_read_only();
	}

	/**
	 * Per-call `configure` grant. Writing credential/secret fields over MCP is
	 * gated on this and it is OFF by default — even a write-scoped connection
	 * cannot rewrite an API token or password unless it was granted the
	 * explicit `configure` scope. Null means "no per-call grant" (the pairing
	 * token / JSON-RPC path), where it falls back to a filter. (#116)
	 *
	 * @var bool|null
	 */
	private static $configure_override = null;

	/**
	 * Set whether the active credential may write secret fields (the OAuth
	 * `configure` scope). Passing null clears it back to the filter default.
	 *
	 * @param bool|null $can_configure Whether the credential carries `configure`.
	 */
	public static function set_configure_override( ?bool $can_configure ): void {
		self::$configure_override = $can_configure;
	}

	/**
	 * Whether the active MCP credential may write credential/secret fields.
	 * Uses the per-call override (OAuth `configure` scope) when set; otherwise
	 * the `xspeed_mcp_allow_credential_writes` filter, which defaults to false
	 * so credential writes are off by default on every connection — including
	 * the pairing token. A site owner who wants an agent to manage credentials
	 * opts in by returning true from that filter. (#116)
	 */
	public static function can_configure(): bool {
		if ( null !== self::$configure_override ) {
			return self::$configure_override;
		}
		/**
		 * Allow MCP connections to write credential (secret) fields. Off by
		 * default; see docs/MCP-SERVER.md. Only calls with no OAuth scope reach
		 * it, such as the pairing token and the broker route.
		 * Mcp_Server::authorize() sets the override from every OAuth token's
		 * scope, so no filter can give an OAuth client more than the admin
		 * approved on the consent screen.
		 *
		 * @param bool $allow Whether credential writes over MCP are permitted.
		 */
		return (bool) apply_filters( 'xspeed_mcp_allow_credential_writes', false );
	}

	/**
	 * Full tool catalog: name => descriptor. `handler` is a callable
	 * ( array $args ) : array|\WP_Error. `write` marks tools that mutate
	 * state (used for read-only scope enforcement).
	 *
	 * @return array<string, array{description:string, inputSchema:array, handler:callable, write:bool}>
	 */
	public static function catalog(): array {
		$catalog = array(
			'get_cache_status' => array(
				'description' => 'Get cache status for this WordPress site: whether caching is enabled, cache stats (cached pages, size, hit ratio, last purge), and the detected web server.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => false,
				'handler'     => array( self::class, 'get_cache_status' ),
			),
			'list_modules'     => array(
				'description' => 'List all xSpeed modules (free and Pro) with their settings schema and status.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => false,
				'handler'     => array( self::class, 'list_modules' ),
			),
			'get_site_info'    => array(
				'description' => 'Get facts about this site and install: whether xSpeed Pro is active and licensed, plugin/WordPress/PHP versions, and the detected web server. Use this rather than inferring the tier from the module list. `addons` maps each separately licensed add-on to `{licensed, status, verified_at, source, grace_ends_at, expires_at}`. `licensed` says whether the add-on\'s licence is active. `status` is the licence status the site has stored (`valid`, `expired`, `inactive`, and so on), or null when no key is stored. `verified_at` is when the licence server last answered (unix seconds), `source` says where the stored answer came from (`server`, `cache`, `stale` or `local`), `grace_ends_at` is when a local grace period ends, and `expires_at` is when the licence expires (null for lifetime); each is null when the add-on does not say. All are read from stored state, never from the licence server. `addons` is `{}` when no add-on reports. A licensed add-on may still have nothing set up.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => false,
				'handler'     => array( self::class, 'get_site_info' ),
			),
			'optimize_site'    => array(
				'description' => 'Make this site faster, end to end: measure, apply the recommended settings ONE AT A TIME, check the page still renders after each, and undo any change that breaks it. Returns what was applied, the site\'s performance score, `next_steps` (riskier settings that could help but are NOT applied automatically), and `unfixable` (problems no caching plugin can reach). ALWAYS relay all three to the user: report the score and what is still wrong, then — if `next_steps` is non-empty — describe each one WITH its stated `risk` and ASK whether to run again with aggressiveness "aggressive". Never enable aggressive settings without the user agreeing first, and never present `unfixable` items as things you can solve; they need the site owner or the host. A site where nothing was left to do is a real, good answer — say so plainly rather than apologising or retrying. Use `dry_run` to preview the plan. The `score` object carries `age_seconds` and `stale`: quote the score WITH how recently it was measured, and never describe a stale score as the result this run produced — when a measurement could not be taken, say the number is old rather than implying it is current. WHEN CHANGES WERE APPLIED the response carries `verify_urls` and `verify_note`: the safety checks read HTML in PHP and cannot execute JavaScript, so a page can pass every one of them and still be broken in a browser. Before reporting success, OPEN each URL in `verify_urls` if you have any way to load a page and confirm it renders with no console errors; if you cannot, tell the user those URLs need checking and what a problem would look like. `verified: true` means the HTML checks passed — it is not a statement that the site works.',
				'inputSchema' => self::object_schema(
					array(
						'aggressiveness' => array(
							'type'        => 'string',
							'enum'        => array( 'safe', 'standard', 'aggressive' ),
							'description' => 'How far to go. Defaults to standard.',
						),
						'dry_run'        => array(
							'type'        => 'boolean',
							'description' => 'Return the plan without changing anything.',
						),
						'measure_score'  => array(
							'type'        => 'string',
							'enum'        => array( 'auto', 'never', 'always' ),
							'description' => 'Whether to take a fresh PageSpeed measurement. auto (default) measures when the stored score is stale and after changes land; never reuses the stored score; always measures even for a dry run. Measurements are rate-limited, so a run inside the cooldown returns the stored score with its age rather than a new one.',
						),
						'target_score'   => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 100,
							'description' => 'Repeat the optimize cycle toward this score instead of running a single pass. Each round costs a real PageSpeed measurement and up to two minutes, so pass it only when the user asked for a specific number. Requires the iterative tuner; without it the run is a single pass and the report says so in `stopped_because`. The run also stops early when further rounds stop helping — either way, read `stopped_because` and relay it rather than retrying.',
						),
						'max_rounds'     => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Ceiling on rounds when target_score is set. Clamped to what the tuner allows.',
						),
					),
					array()
				),
				'write'       => true,
				'handler'     => array( self::class, 'optimize_site' ),
			),
			'run_benchmark'    => array(
				'description' => 'Run a before/after cache benchmark on the home page and return the timings. Each side reports bytes (decoded payload) and bytes_transferred (compressed wire size).',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => false,
				'handler'     => array( self::class, 'run_benchmark' ),
			),
			'get_pro_audit'    => array(
				'description' => 'Personalized list of Pro features that would benefit THIS site, from its current settings and cache stats.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => false,
				'handler'     => array( self::class, 'get_pro_audit' ),
			),
			'purge_cache'      => array(
				'description' => 'Purge the site cache and report what was actually cleared, what was skipped and why. "type" selects what to purge: all, page, assets, object, rest, cloudflare, or cdn. Defaults to all.',
				'inputSchema' => self::object_schema(
					array(
						'type' => array(
							'type'        => 'string',
							'enum'        => self::PURGE_TYPES,
							'description' => 'What to purge. Defaults to "all".',
						),
					),
					array()
				),
				'write'       => true,
				'handler'     => array( self::class, 'purge_cache' ),
			),
			'toggle_cache'     => array(
				'description' => 'Enable or disable page caching. Installs/removes the cache drop-in and WP_CACHE constant as needed.',
				'inputSchema' => self::object_schema(
					array(
						'enabled' => array(
							'type'        => 'boolean',
							'description' => 'true to enable caching, false to disable.',
						),
					),
					array( 'enabled' )
				),
				'write'       => true,
				'handler'     => array( self::class, 'toggle_cache' ),
			),
			'get_settings'     => array(
				'description' => 'Read the settings for a given xSpeed module (e.g. "minify", "gzip"). Returns schema-validated values.',
				'inputSchema' => self::object_schema(
					array(
						'module' => array(
							'type'        => 'string',
							'description' => 'The module slug, e.g. "minify".',
						),
					),
					array( 'module' )
				),
				'write'       => false,
				'handler'     => array( self::class, 'get_settings' ),
			),
			'update_settings'  => array(
				'description' => 'Update settings for a given xSpeed module. "values" is an object of setting keys to new values; unknown keys are stripped and invalid values rejected by the module schema. To change several modules in one call, pass "patch" instead of "module" and "values": every module is checked first, and nothing is written unless all of them pass.',
				'inputSchema' => self::object_schema(
					array(
						'module' => array(
							'type'        => 'string',
							'description' => 'The module slug, e.g. "minify". Required unless "patch" is given.',
						),
						'values' => array(
							'type'        => 'object',
							'description' => 'Map of setting keys to new values. Required unless "patch" is given.',
						),
						'patch'  => array(
							'type'        => 'object',
							'description' => 'Map of module slugs to maps of setting keys to new values, e.g. {"minify":{"minify_css":true},"lazy":{"lazy_images":true}}. Use instead of "module" and "values".',
						),
					),
					array()
				),
				'write'       => true,
				'handler'     => array( self::class, 'update_settings' ),
			),
			// --- Promoted high-value actions: dedicated typed tools so the AI
			// calls them directly (no run_command hop). Each is a thin wrapper
			// over Cli_Bridge, so Free tools can drive Pro actions (psi, ccss)
			// without a cross-repo class reference, and none can drift from the
			// CLI. ---
			'purge_cloudflare' => array(
				'description' => 'Purge the Cloudflare edge cache for this site (requires Cloudflare connected in the Cloudflare module).',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => true,
				'handler'     => array( self::class, 'purge_cloudflare' ),
			),
			'scan_database'    => array(
				'description' => 'Preview database bloat — post revisions, auto-drafts, trashed posts, spam comments, expired transients, orphaned meta, orphaned term relationships — with a count per category. Deletes NOTHING. Also returns the confirm_token that clean_database requires, so this is always the first step before any deletion. The token covers the categories in `types`, or, when `types` is omitted, the Auto-Cleanup Types set in the Database module. With neither, no token is issued.',
				'inputSchema' => self::object_schema(
					array(
						'types' => array(
							'type'        => 'array',
							'description' => 'The categories the confirm_token will allow clean_database to delete, as the category keys the scan reports (for example "post_revisions"). Omit to use the Auto-Cleanup Types setting.',
							'items'       => array( 'type' => 'string' ),
						),
					),
					array()
				),
				'write'       => false,
				'handler'     => array( self::class, 'scan_database' ),
			),
			'clean_database'   => array(
				'description' => 'PERMANENTLY DELETE database bloat. Deletes exactly the categories the confirm_token was minted for by scan_database, and nothing else. This is not a cache purge: it destroys real content and CANNOT be undone. Requires a confirm_token from scan_database, which shows the caller exactly what would be removed, and the site owner\'s approval: the first call is refused with an approval_id, the owner approves or denies it in wp-admin, and the same call with that approval_id then runs once.',
				'inputSchema' => self::object_schema(
					array(
						'confirm_token' => array(
							'type'        => 'string',
							'description' => 'The token returned by scan_database. Required — it proves the caller has seen what will be deleted. Expires after 5 minutes and is invalidated if the database changes.',
						),
						'approval_id'   => array(
							'type'        => 'string',
							'description' => 'The id from an earlier refusal, once the site owner has approved that exact call in wp-admin. One approval covers one run.',
						),
					),
					array( 'confirm_token' )
				),
				'write'       => true,
				// Typed, so no `risk` to read: say it here for the destructiveHint.
				'destructive' => true,
				'handler'     => array( self::class, 'clean_database' ),
			),
			'flush_object_cache' => array(
				'description' => 'Flush the persistent object cache (Redis / Memcached), if enabled. On multisite this clears every site in the network unless `subsite` is true, and only a connection made by a network administrator may do that: any other connection is refused and should pass `subsite: true`.',
				'inputSchema' => self::object_schema(
					array(
						'subsite' => array(
							'type'        => 'boolean',
							'description' => 'Multisite only: flush just the site whose MCP endpoint this call reached, as `wp xspeed objcache flush --site --url=<that site>` does. Other sites and network-wide data keep their cache. Ignored on a single site.',
						),
					),
					array()
				),
				'write'       => true,
				'handler'     => array( self::class, 'flush_object_cache' ),
			),
			'start_preloader'  => array(
				'description' => 'Start the cache preloader — crawls the sitemap to warm the page cache in the background.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => true,
				'handler'     => array( self::class, 'start_preloader' ),
			),
			'run_score'        => array(
				'description' => 'Run an external performance audit (PageSpeed Insights, or GTmetrix when configured) against this site. Running it counts as the opt-in for external scores. With the site\'s own API key the score plus Core Web Vitals come back in the response; a keyless PageSpeed audit on a Hub-connected site is queued instead — the response says so, and the result lands in the history a minute or two later (poll with run_command "score status", or read get_score_history). Spends the site\'s own configured API quota when a key is set.',
				'inputSchema' => self::object_schema(
					array(
						'target'   => array(
							'type'        => 'string',
							'description' => 'URL to audit. Defaults to the configured URL, then the home page.',
						),
						'strategy' => array(
							'type'        => 'string',
							'enum'        => array( 'mobile', 'desktop' ),
							'description' => 'mobile (default) or desktop. PageSpeed Insights only.',
						),
						'provider' => array(
							'type'        => 'string',
							'description' => 'Audit provider, when the site has more than one configured.',
						),
						'force'    => array(
							'type'        => 'boolean',
							'description' => 'Re-run even when a recent cached result exists. Use after a change you want measured immediately.',
						),
					),
					array()
				),
				// Classified `write`, deliberately. #147 asked whether a
				// read-only grant should be able to call this, since a run
				// changes no site CONFIGURATION. But it spends the site's own
				// metered PSI/GTmetrix quota and persists a Score_Store row,
				// and "read-only" should mean a call cannot cost the owner
				// anything. The gap this closes is that Free had NO typed
				// trigger at all: run_pagespeed is conditional on the Pro-only
				// `xspeed psi` command and silently drops off tools/list here,
				// leaving only run_command — also write, and a gateway to the
				// entire CLI surface. A write-scoped Hub connection now gets a
				// first-class trigger instead of the blunt instrument.
				'write'       => true,
				'handler'     => array( self::class, 'run_score' ),
			),
			'run_pagespeed'    => array(
				'description' => 'Run an external performance audit (PageSpeed Insights, or GTmetrix when configured) and return the score + Core Web Vitals. Defaults to the site home page, mobile strategy. Running it counts as the opt-in for external scores; a keyless PageSpeed audit routes through xSpeed Hub when the site is connected.',
				'inputSchema' => self::object_schema(
					array(
						'url'      => array(
							'type'        => 'string',
							'description' => 'URL to audit. Defaults to the site home page.',
						),
						'strategy' => array(
							'type'        => 'string',
							'enum'        => array( 'mobile', 'desktop' ),
							'description' => 'Audit strategy. Defaults to "mobile".',
						),
						'force'    => array(
							'type'        => 'boolean',
							'description' => 'Re-run even when a recent cached result exists. Use after a change you want measured immediately.',
						),
						'provider' => array(
							'type'        => 'string',
							'description' => 'Audit provider, when the site has more than one configured.',
						),
					),
					array()
				),
				// `write`, matching run_score — the two dispatch to the same
				// `xspeed psi` and cost the owner the same metered quota, so
				// classifying them oppositely let a read-only grant make a real
				// outbound audit through this one while the other refused it.
				// Aligned toward write rather than read: generate_critical_css
				// sets the precedent that spending an external quota is a write
				// even when no site configuration changes. (QA B2 on #162)
				'write'       => true,
				'handler'     => array( self::class, 'run_pagespeed' ),
			),
			'generate_critical_css' => array(
				'description' => 'Generate above-the-fold Critical CSS for one page (Pro). Calls the external generator and stores the result for that page\'s template. Defaults to the site home page; pass url to build it for another page or template.',
				'inputSchema' => self::object_schema(
					array(
						'url' => array(
							'type'        => 'string',
							'description' => 'Page on this site to generate Critical CSS for, as a full URL or a path such as /pricing/. Defaults to the site home page.',
						),
					),
					array()
				),
				'write'       => true,
				'handler'     => array( self::class, 'generate_critical_css' ),
			),
			'get_health'       => array(
				'description' => 'Full health diagnostics: every Health check (drop-in, WP_CACHE, server rewrite, expiry-vs-preload, Set-Cookie poisoning, conflicts), cache stats, hourly hit/miss buckets, the daily hit-ratio series, and recent activity. The single best first call when diagnosing a low hit ratio.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => false,
				'handler'     => array( self::class, 'get_health' ),
			),
			'get_benchmark_history' => array(
				'description' => 'Stored benchmark runs (oldest to newest: timestamps, uncached/cached ms, savings, transfer bytes) plus recent settings-change events for correlating a change with its performance effect.',
				'inputSchema' => self::object_schema(
					array(
						'limit' => array(
							'type'        => 'integer',
							'description' => 'Max runs to return (default 100).',
						),
					),
					array()
				),
				'write'       => false,
				'handler'     => array( self::class, 'get_benchmark_history' ),
			),
			'get_score_history' => array(
				'description' => 'Stored EXTERNAL audit runs (PageSpeed Insights / GTmetrix): score, Core Web Vitals (LCP/FCP/CLS/TBT/SI/TTFB), which tool ran it, and the report link where one exists. Failed runs are included: ok is false and error says why, with score null. Never average or trend a run whose ok is false — it measured nothing. Read-only — returns what this site already measured and never starts a new audit. Use run_score to actually run one.',
				'inputSchema' => self::object_schema(
					array(
						'limit' => array(
							'type'        => 'integer',
							'description' => 'Max runs to return, newest first (default 100).',
						),
					),
					array()
				),
				'write'       => false,
				'handler'     => array( self::class, 'get_score_history' ),
			),
			// --- Actions promoted out of the generated `xspeed_*` aliases.
			// Each was previously reachable ONLY as an `action` string on a
			// coarse generated tool that was marked write regardless, so a
			// read-only connection lost the read ones. Typed here with an
			// honest kind so the AI stops guessing and the deny-list has one
			// name per action. ---
			'get_cache_inventory' => array(
				'description' => 'Inspect what is actually in the page cache: which pages are cached and how old they are, or where the disk usage goes. Read-only.',
				'inputSchema' => self::object_schema(
					array(
						'detail' => array(
							'type'        => 'string',
							'enum'        => array( 'pages', 'size' ),
							'description' => '"pages" lists cached pages and their age; "size" breaks down disk usage. Defaults to "pages".',
						),
						'limit'  => array(
							'type'        => 'string',
							'description' => 'Max rows to return (pages only).',
						),
					),
					array()
				),
				'write'       => false,
				'handler'     => array( self::class, 'get_cache_inventory' ),
			),
			'get_purge_log'    => array(
				'description' => 'Recent cache purges and what triggered each one. Use it to explain why a page stopped being cached. Read-only.',
				'inputSchema' => self::object_schema(
					array(
						'limit' => array(
							'type'        => 'string',
							'description' => 'Max entries to return.',
						),
					),
					array()
				),
				'write'       => false,
				'handler'     => array( self::class, 'get_purge_log' ),
			),
			'recheck_rewrite_rules' => array(
				'description' => 'Re-verify the server rewrite rules that route requests to the cache, and repair them if they drifted.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => true,
				'handler'     => array( self::class, 'recheck_rewrite_rules' ),
			),
			'set_cloudflare_dev_mode' => array(
				'description' => 'Turn Cloudflare development mode on or off. On bypasses the edge cache for ~3 hours so origin changes show immediately.',
				'inputSchema' => self::object_schema(
					array(
						'enabled' => array(
							'type'        => 'boolean',
							'description' => 'true turns development mode on, false turns it off.',
						),
					),
					array( 'enabled' )
				),
				'write'       => true,
				'handler'     => array( self::class, 'set_cloudflare_dev_mode' ),
			),
			'optimize_database' => array(
				'description' => 'Run table optimization on the WordPress database (reclaims space after cleanup). Separate from clean_database, which deletes bloat rows.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => true,
				'handler'     => array( self::class, 'optimize_database' ),
			),
			'get_object_cache_status' => array(
				'description' => 'Object cache state: whether the drop-in is installed, which backend is configured, and the server snippet needed to enable it. Read-only.',
				'inputSchema' => self::object_schema(
					array(
						'detail' => array(
							'type'        => 'string',
							'enum'        => array( 'status', 'snippet' ),
							'description' => '"status" reports the current state; "snippet" returns the server config to enable it. Defaults to "status".',
						),
					),
					array()
				),
				'write'       => false,
				'handler'     => array( self::class, 'get_object_cache_status' ),
			),
			'toggle_object_cache' => array(
				'description' => 'Enable or disable the object cache drop-in. Verify the backend with test_object_cache first — enabling against an unreachable server slows every request.',
				'inputSchema' => self::object_schema(
					array(
						'enabled'  => array(
							'type'        => 'boolean',
							'description' => 'true installs the drop-in, false removes it.',
						),
						'takeover' => array(
							'type'        => 'boolean',
							'description' => 'With enabled=true: switch from the plugin that owns object-cache.php. Without it, enabling refuses while another plugin owns the file.',
						),
						'restore'  => array(
							'type'        => 'boolean',
							'description' => 'With enabled=false: put back the plugin xSpeed switched from.',
						),
					),
					array( 'enabled' )
				),
				'write'       => true,
				'handler'     => array( self::class, 'toggle_object_cache' ),
			),
			'manage_critical_css' => array(
				'description' => 'List the stored Critical CSS entries, or clear them so they regenerate. Use generate_critical_css to create them.',
				'inputSchema' => self::object_schema(
					array(
						'action' => array(
							'type'        => 'string',
							'enum'        => array( 'list', 'clear' ),
							'description' => '"list" returns what is stored; "clear" deletes it.',
						),
					),
					array( 'action' )
				),
				'write'       => true,
				'handler'     => array( self::class, 'manage_critical_css' ),
			),
			'get_preloader_status' => array(
				'description' => 'Cache preloader progress: whether a run is active, how far through the URL list it is. Read-only.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => false,
				'handler'     => array( self::class, 'get_preloader_status' ),
			),
			'stop_preloader'   => array(
				'description' => 'Stop a running cache preload. Safe mid-run — already-warmed pages stay cached.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => true,
				'handler'     => array( self::class, 'stop_preloader' ),
			),
			'purge_url'        => array(
				'description' => 'Purge the cache for ONE URL only (all its variants: device buckets, trailing-slash forms, static-tree copy). Surgical alternative to purge_cache when a single page changed.',
				'inputSchema' => self::object_schema(
					array(
						'url' => array(
							'type'        => 'string',
							'description' => 'Absolute URL or site-relative path, e.g. "https://site.com/about/" or "/about/".',
						),
					),
					array( 'url' )
				),
				'write'       => true,
				'handler'     => array( self::class, 'purge_url' ),
			),
			'test_object_cache' => array(
				'description' => 'Live connect + read/write probe of the configured Redis/Memcached backend using the saved Object Cache settings. Verifies the credentials actually work — writing settings alone does not.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => false,
				'handler'     => array( self::class, 'test_object_cache' ),
			),
			'cloudflare_verify' => array(
				'description' => 'Verify the saved Cloudflare credentials against the Cloudflare API (token/zone check). Read-only — use purge_cloudflare to purge the edge.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => false,
				'handler'     => array( self::class, 'cloudflare_verify' ),
			),
			'list_commands'    => array(
				'description' => 'List every xSpeed command that run_command can invoke (name, description, module, options). Use this to discover the full action surface beyond the curated + dedicated tools.',
				'inputSchema' => self::object_schema( array(), array() ),
				'write'       => false,
				'handler'     => array( self::class, 'list_commands' ),
			),
			'run_command'      => array(
				'description' => 'Run any xSpeed command — the full CLI surface (~50 commands across every module: cache, cloudflare, database, critical/unused CSS, pagespeed, images, migration, preloader, object cache, analytics, RUM, smart-* and more). Call list_commands first to discover names + options. Examples: run_command("cloudflare purge"), run_command("psi", {}, {"url":"https://site.com","strategy":"mobile"}). Permanently destructive commands need the site owner\'s approval, and this gateway is not a way around it: the first call is refused with an approval_id, the owner approves or denies it in wp-admin, and the same call with that approval_id then runs once. "database clean" also needs the confirm_token from scan_database, which previews exactly what would be deleted.',
				'inputSchema' => self::object_schema(
					array(
						'command' => array(
							'type'        => 'string',
							'description' => 'Command name, e.g. "cloudflare purge" or "database scan" (the "xspeed " prefix is optional).',
						),
						'args'    => array(
							'type'        => 'array',
							'description' => 'Positional arguments, if the command takes any.',
							'items'       => array( 'type' => 'string' ),
						),
						'options' => array(
							'type'        => 'object',
							'description' => 'Named options / flags, e.g. { "url": "https://site.com", "strategy": "mobile", "force": true }.',
						),
						'confirm_token' => array(
							'type'        => 'string',
							'description' => 'For "database clean" only: the token from scan_database, which previews exactly what would be deleted. On a site that has switched owner approval off, every destructive command takes one, returned by the first refusal.',
						),
						'approval_id'   => array(
							'type'        => 'string',
							'description' => 'The id from an earlier refusal, once the site owner has approved that exact call in wp-admin. One approval covers one run.',
						),
					),
					array( 'command' )
				),
				'write'       => true,
				'handler'     => array( self::class, 'run_command' ),
			),
		);

		// Dedicated tools that wrap a command only present when a given
		// module is active (e.g. Pro): drop them if the command isn't
		// registered, so we never advertise a tool that always fails. The
		// action stays reachable via run_command if the command exists.
		$conditional = self::CONDITIONAL_TOOL_COMMANDS;

		/*
		 * Tools that are ALWAYS in the catalog, mapped to the command they
		 * cover. These are listed separately from $conditional because the
		 * two roles are different and used to be conflated in one map: this
		 * set only tells the alias generator "don't emit an alias for this
		 * command, a typed tool already covers it" — it must never drop a
		 * tool.
		 *
		 * That conflation is exactly what broke get_settings/update_settings:
		 * they were mapped to `xspeed settings`, a command that did not exist,
		 * so the drop loop unset them on every request and they never reached
		 * tools/list. `xspeed settings` now exists (SettingsModule), but the
		 * split is what stops the class of bug recurring — an unconditional
		 * tool can no longer be removed by a command going away. (#149/#153)
		 */
		$always = self::ALWAYS_TOOL_COMMANDS;

		$commands = Cli_Bridge::commands();
		foreach ( $conditional as $tool => $command ) {
			if ( ! isset( $commands[ $command ] ) ) {
				unset( $catalog[ $tool ] );
			}
		}
		/*
		 * One dedicated tool per xSpeed CLI command, generated from the same
		 * Cli_Bridge catalog the CLI registers from — so the AI can reach the
		 * long tail without the list_commands -> run_command hop, and the
		 * generated set can never drift from the CLI.
		 *
		 * An action a typed tool above runs is left out of the generated
		 * tool. The `isset()` guard below only catches NAME collisions, and a
		 * generated name never collides — `xspeed cf` becomes `xspeed_cf`,
		 * which is not `purge_cloudflare`. So both used to ship: two tools for
		 * one action, and a per-tool permission on one name silently
		 * bypassable via the other.
		 *
		 * The exclusion is per ACTION. It used to be per command, so one
		 * typed tool on `xspeed objcache` hid `get`, `set`, `flush-log` and
		 * the rest, which then had no tool at all. A proxy that refuses
		 * run_command could not reach them.
		 */
		$covered = self::typed_coverage( $catalog, array_merge( $conditional, $always ) );
		foreach ( self::cli_generated_tools( $covered ) as $name => $spec ) {
			if ( ! isset( $catalog[ $name ] ) ) {
				$catalog[ $name ] = $spec;
			}
		}

		/**
		 * Add private tools owned by an installed extension.
		 *
		 * Extensions receive an EMPTY map and may only add new names. Core tool
		 * definitions cannot be replaced through this seam. A `hidden` tool is
		 * callable through the authenticated per-site proxy but omitted from
		 * tools/list. This is for broker-run workflows whose public tool must not
		 * be advertised until the broker-side worker exists.
		 *
		 * `hidden` is not a permission: the proxy takes the same pairing token
		 * the public channel does. It withholds a tool from discovery and from
		 * an OAuth grant, nothing more. See the gate in invoke().
		 *
		 * `hidden` must be a real bool when present. It decides whether a tool
		 * is reachable from the public channel at all, so a truthy string is
		 * the kind of near-miss that should be rejected rather than guessed at.
		 * Specs that fail any check here are skipped, not repaired.
		 *
		 * @param array<string,array<string,mixed>> $tools Extension tool specs.
		 */
		$extensions = apply_filters( 'xspeed_mcp_extension_tools', array() );
		if ( is_array( $extensions ) ) {
			foreach ( $extensions as $name => $spec ) {
				if (
					! is_string( $name )
					|| 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $name )
					|| isset( $catalog[ $name ] )
					|| ! is_array( $spec )
					|| ! isset( $spec['description'], $spec['inputSchema'], $spec['handler'], $spec['write'] )
					|| ! is_string( $spec['description'] )
					|| ! is_array( $spec['inputSchema'] )
					|| ! is_callable( $spec['handler'] )
					|| ! is_bool( $spec['write'] )
					|| ( isset( $spec['hidden'] ) && ! is_bool( $spec['hidden'] ) )
				) {
					continue;
				}
				$catalog[ $name ] = $spec;
			}
		}

		return $catalog;
	}

	/**
	 * Generate one MCP tool per registered xSpeed CLI command. Each wraps
	 * Cli_Bridge::run(): the tool's `action` (the command's first positional,
	 * e.g. `verify`/`purge` for `xspeed cf`) plus any named options are passed
	 * straight through. Tool names are the command with the `xspeed ` prefix
	 * dropped and spaces -> underscores (`xspeed cf` -> `xspeed_cf`).
	 *
	 * A command some of whose actions a typed tool runs gets a tool limited
	 * to the rest: its `action` enum names only those, its `risk` keeps each
	 * one's own level, and its handler refuses any other action, naming the
	 * typed tool for it. A command a typed tool covers whole (`*`), or whose
	 * every remaining action is owner-only, gets no tool.
	 *
	 * @param array<string,array<string,string>> $covered typed_coverage(): command => action => typed tool.
	 * @return array<string, array<string,mixed>>
	 */
	private static function cli_generated_tools( array $covered = array() ): array {
		$tools = array();
		foreach ( Cli_Bridge::commands() as $command => $spec ) {
			$command = (string) $command;
			$typed   = $covered[ $command ] ?? array();
			// Every action has a typed tool with a real schema and an honest
			// read/write kind.
			if ( isset( $typed['*'] ) ) {
				continue;
			}
			// A command no MCP call may run is not offered as a tool.
			// invoke() still refuses it by name.
			if ( self::command_fully_blocked( $command ) ) {
				continue;
			}
			$tool_name = self::cli_tool_name( $command );
			if ( '' === $tool_name ) {
				continue;
			}

			// The actions an MCP call may run here: owner-only and blocked
			// ones are refused by invoke() on every route anyway.
			$levels    = self::command_action_levels( $command, $spec );
			$reachable = array();
			foreach ( $levels as $action => $level ) {
				if ( 'owner' !== $level && '' === self::blocked_hit( $command, (string) $action ) ) {
					$reachable[] = (string) $action;
				}
			}

			// Prefer the AI-facing hint. `shortdesc` is CLI help — written for
			// someone who already chose the command — so it says what the
			// output looks like, never when to reach for it. That is exactly
			// the question a model is answering when it reads tools/list, and
			// it is why 36 of these descriptions open with "Show". A module
			// that has not been given a hint yet keeps its shortdesc, so this
			// improves incrementally instead of needing all 40 at once. (#184)
			$description = '' !== ( $spec['ai_hint'] ?? '' )
				? $spec['ai_hint']
				: ( '' !== $spec['shortdesc']
					? $spec['shortdesc']
					: sprintf( 'Run the "%s" xSpeed command.', $command ) );

			if ( empty( $typed ) ) {
				list( $write, $write_actions, $read_actions ) = self::cli_write_profile( $command, $spec['synopsis'], $spec['risk'] ?? null );

				$tools[ $tool_name ] = array(
					'description'   => $description,
					'inputSchema'   => self::generated_schema( $spec['synopsis'] ),
					'write'         => $write,
					// The action values that mutate state. When set, read-only
					// enforcement is per-ACTION (a read-only grant may still call
					// the tool with a read action like "status"/"scan").
					'write_actions' => $write_actions,
					// The complement — actions positively classified as reads.
					// action_writes() allowlists against THIS rather than negating
					// write_actions, so an action added to a command later is
					// refused under a read-only grant until it has been
					// classified, instead of silently becoming callable.
					'read_actions'  => $read_actions,
					// Published in tools/list (_meta.xspeed.risk) so the Hub can
					// enforce the same levels without its own copy of them.
					'risk'          => self::normalize_risk( $spec['risk'] ?? null ),
					// The command takes a credential: an MCP call needs the
					// `configure` grant (configure_command()).
					'configure'     => ! empty( $spec['configure'] ),
					'command'       => $command,
					'actions'       => $reachable,
					'handler'       => self::cli_handler_for( $command, $spec['synopsis'] ),
				);
				continue;
			}

			// What no typed tool runs. Synopsis order, so the enum reads the
			// way the CLI help does.
			$left = array_values(
				array_filter(
					$reachable,
					static function ( string $action ) use ( $typed ): bool {
						return ! isset( $typed[ $action ] );
					}
				)
			);
			if ( empty( $left ) ) {
				continue;
			}
			$named = array_values( array_diff( $left, array( '' ) ) );
			// The action is a property only a command with an `action`
			// positional has; without one the rest cannot be told apart.
			if ( ! empty( $named ) && ! self::has_action_positional( $spec['synopsis'] ) ) {
				continue;
			}

			$risk          = array();
			$write_actions = array();
			$read_actions  = array();
			foreach ( $left as $action ) {
				$risk[ $action ] = $levels[ $action ];
				if ( 'read' === $levels[ $action ] ) {
					$read_actions[] = $action;
				} else {
					$write_actions[] = $action;
				}
			}

			$elsewhere = array();
			foreach ( $typed as $action => $tool ) {
				$elsewhere[] = sprintf( '%s: %s', '' === (string) $action ? '(no action)' : (string) $action, $tool );
			}
			$description .= sprintf(
				' This tool runs only these actions: %s. The others have their own tools (%s).',
				implode( ', ', array_map( static fn( string $a ): string => '' === $a ? '(no action)' : $a, $left ) ),
				implode( '; ', $elsewhere )
			);

			$tools[ $tool_name ] = array(
				'description'   => $description,
				'inputSchema'   => self::generated_schema( $spec['synopsis'], $named, ! in_array( '', $left, true ) ),
				'write'         => ! empty( $write_actions ),
				'write_actions' => $write_actions,
				'read_actions'  => $read_actions,
				// Only the levels of the actions this tool runs, so a proxy
				// reading _meta.xspeed.risk sees exactly what it can reach.
				'risk'          => $risk,
				'configure'     => ! empty( $spec['configure'] ),
				'command'       => $command,
				'actions'       => $left,
				'handler'       => self::residual_handler( self::cli_handler_for( $command, $spec['synopsis'] ), $left, $typed ),
			);
		}
		return $tools;
	}

	/**
	 * The input schema of a generated tool, from the command's synopsis:
	 * positional args become string properties (the first is usually the
	 * action, exposed with its allowed values as an enum); assoc args become
	 * named options.
	 *
	 * @param array         $synopsis        Command synopsis.
	 * @param string[]|null $actions         The `action` values this tool takes; null keeps the synopsis enum.
	 * @param bool          $action_required Whether a call must name one.
	 */
	private static function generated_schema( array $synopsis, ?array $actions = null, bool $action_required = false ): array {
		$properties = array();
		$required   = array();
		foreach ( $synopsis as $arg ) {
			if ( ! isset( $arg['name'] ) ) {
				continue;
			}
			$arg_name = (string) $arg['name'];
			if ( 'positional' !== ( $arg['type'] ?? 'positional' ) && isset( $arg['mcp_name'] ) && is_string( $arg['mcp_name'] ) && '' !== $arg['mcp_name'] ) {
				$arg_name = $arg['mcp_name'];
			}
			$is_optional = ! empty( $arg['optional'] );
			$is_flag     = isset( $arg['type'] ) && 'flag' === $arg['type'];
			$prop        = array(
				// Cli_Bridge::normalize_flags() still accepts "true" and "false".
				'type'        => $is_flag ? 'boolean' : 'string',
				'description' => isset( $arg['description'] ) ? (string) $arg['description'] : '',
			);
			if ( isset( $arg['options'] ) && is_array( $arg['options'] ) && ! empty( $arg['options'] ) ) {
				$prop['enum'] = array_values( array_map( 'strval', $arg['options'] ) );
			}
			if ( null !== $actions && 'action' === $arg_name ) {
				$prop['enum'] = array_values( $actions );
				$is_optional  = ! $action_required;
			}
			$properties[ $arg_name ] = $prop;
			if ( ! $is_optional && ! $is_flag ) {
				$required[] = $arg_name;
			}
		}
		return self::object_schema( $properties, $required );
	}

	/**
	 * Whether the synopsis has the positional generated tools call `action`.
	 *
	 * @param array $synopsis Command synopsis.
	 */
	private static function has_action_positional( array $synopsis ): bool {
		foreach ( $synopsis as $arg ) {
			if ( 'action' === ( $arg['name'] ?? '' ) && 'positional' === ( $arg['type'] ?? 'positional' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Wrap a generated handler so it runs only the actions its tool lists.
	 *
	 * The schema's enum is advice to the client, not a check, and the
	 * command itself accepts every action. Without this the tool would be a
	 * second door onto actions a typed tool owns: a per-tool permission on
	 * the typed name would not hold on this one.
	 *
	 * @param callable              $inner   cli_handler_for().
	 * @param string[]              $allowed Actions this tool runs; '' allows a call with none.
	 * @param array<string,string>  $typed   Action => typed tool, for the refusal.
	 */
	private static function residual_handler( callable $inner, array $allowed, array $typed ): callable {
		return static function ( array $tool_args ) use ( $inner, $allowed, $typed ) {
			$action = $tool_args['action'] ?? '';
			if ( ! is_string( $action ) || ! in_array( $action, $allowed, true ) ) {
				$label = is_scalar( $action ) ? (string) $action : '';
				$other = is_string( $action ) && isset( $typed[ $action ] ) ? $typed[ $action ] : '';
				return new \WP_Error(
					'xspeed_mcp_action_elsewhere',
					'' !== $other
						? sprintf(
							/* translators: 1: action name, 2: tool name. */
							__( 'This tool does not run "%1$s". Use the %2$s tool for it.', 'xspeed' ),
							'' === $label ? __( '(no action)', 'xspeed' ) : $label,
							$other
						)
						: sprintf(
							/* translators: %s: comma-separated action names. */
							__( 'Pass an action this tool runs: %s.', 'xspeed' ),
							implode( ', ', array_filter( $allowed, 'strlen' ) )
						),
					array( 'status' => 400 )
				);
			}
			return $inner( $tool_args );
		};
	}

	/**
	 * The actions a typed tool runs, for the tools in this catalog: command
	 * => action => tool, `*` when one tool runs the whole command.
	 *
	 * @param array<string,array> $catalog Typed tools built so far.
	 * @param array<string,string> $maps    CONDITIONAL_TOOL_COMMANDS + ALWAYS_TOOL_COMMANDS.
	 * @return array<string,array<string,string>>
	 */
	private static function typed_coverage( array $catalog, array $maps ): array {
		$covered = array();
		foreach ( self::TYPED_TOOL_ACTIONS as $tool => $commands ) {
			// A conditional tool dropped above reaches nothing.
			if ( ! isset( $catalog[ $tool ] ) ) {
				continue;
			}
			foreach ( $commands as $command => $actions ) {
				foreach ( $actions as $action ) {
					$covered[ $command ][ (string) $action ] = $tool;
				}
			}
		}
		// A typed tool mapped to a command but missing above keeps hiding
		// that whole command, as before the list existed: two tools for one
		// action is the worse mistake. McpToolParityTest names the tool.
		foreach ( $maps as $tool => $command ) {
			if ( isset( $catalog[ $tool ] ) && ! isset( self::TYPED_TOOL_ACTIONS[ $tool ] ) ) {
				$covered[ $command ]['*'] = $tool;
			}
		}
		return $covered;
	}

	/**
	 * Every action a command takes with its risk level: '' for a call with
	 * no action. A per-action declaration is used as written; a single level
	 * applies to every action; an undeclared command (an add-on that
	 * predates `risk`) is classified by verb, as cli_write_profile() does.
	 *
	 * @param string $command Full command name.
	 * @param array  $spec    Cli_Bridge::commands() entry.
	 * @return array<string,string> action => level.
	 */
	private static function command_action_levels( string $command, array $spec ): array {
		$declared = self::normalize_risk( $spec['risk'] ?? null );
		if ( is_array( $declared ) ) {
			return $declared;
		}

		$enum     = null;
		$optional = true;
		foreach ( (array) ( $spec['synopsis'] ?? array() ) as $arg ) {
			if ( isset( $arg['type'], $arg['options'] ) && 'positional' === $arg['type'] && is_array( $arg['options'] ) ) {
				$enum     = array_map( 'strval', $arg['options'] );
				$optional = ! empty( $arg['optional'] );
				break;
			}
		}

		if ( null === $enum ) {
			if ( is_string( $declared ) ) {
				return array( '' => $declared );
			}
			return array( '' => in_array( trim( $command ), self::CLI_READ_ONLY_COMMANDS, true ) ? 'read' : 'write' );
		}

		$out = array();
		if ( $optional ) {
			$out[''] = is_string( $declared ) ? $declared : 'write';
		}
		foreach ( $enum as $action ) {
			$key         = strtolower( trim( $action ) );
			$out[ $key ] = is_string( $declared )
				? $declared
				: ( in_array( $key, self::CLI_READ_VERBS, true ) ? 'read' : 'write' );
		}
		return $out;
	}

	/**
	 * The full MCP tool catalog in a form another system can check itself
	 * against: every advertised tool with its schema and contract, and every
	 * command action with its risk and the one tool that runs it (null when
	 * no MCP call may). Descriptions are left out, so wording changes do not
	 * read as a different surface. Served by `wp xspeed mcp catalog` and
	 * snapshotted in tests/Fixtures/mcp-catalog.json.
	 *
	 * @return array{schema:int,tools:array<int,array<string,mixed>>,commands:array<string,array<string,array{risk:string,tool:?string}>>}
	 */
	public static function parity_catalog(): array {
		$catalog = self::catalog();
		$covered = self::typed_coverage( $catalog, array_merge( self::CONDITIONAL_TOOL_COMMANDS, self::ALWAYS_TOOL_COMMANDS ) );

		$tools     = array();
		$generated = array();
		foreach ( self::list() as $entry ) {
			$spec    = $catalog[ $entry['name'] ];
			$tools[] = array(
				'name'        => $entry['name'],
				'inputSchema' => $entry['inputSchema'],
				'annotations' => $entry['annotations'],
				'xspeed'      => $entry['_meta']['xspeed'],
			);
			if ( isset( $spec['command'] ) ) {
				foreach ( (array) ( $spec['actions'] ?? array() ) as $action ) {
					$generated[ (string) $spec['command'] ][ (string) $action ] = (string) $entry['name'];
				}
			}
		}
		usort(
			$tools,
			static function ( array $a, array $b ): int {
				return strcmp( (string) $a['name'], (string) $b['name'] );
			}
		);

		$commands = array();
		foreach ( Cli_Bridge::commands() as $command => $spec ) {
			$command = (string) $command;
			foreach ( self::command_action_levels( $command, $spec ) as $action => $level ) {
				$action = (string) $action;
				$tool   = $covered[ $command ][ $action ]
					?? $covered[ $command ]['*']
					?? $generated[ $command ][ $action ]
					?? null;
				if ( 'owner' === $level || '' !== self::blocked_hit( $command, $action ) ) {
					$tool = null;
				}
				$commands[ $command ][ $action ] = array(
					'risk' => $level,
					'tool' => $tool,
				);
			}
		}

		return array(
			'schema'   => 1,
			'tools'    => $tools,
			'commands' => $commands,
		);
	}

	/** Derive an MCP tool name from a CLI command ("xspeed cf" -> "xspeed_cf"). */
	private static function cli_tool_name( string $command ): string {
		$command = trim( preg_replace( '/\s+/', ' ', $command ) ?? '' );
		if ( '' === $command ) {
			return '';
		}
		return str_replace( ' ', '_', $command );
	}

	/** Action verbs that only inspect state (never mutate). */
	private const CLI_READ_VERBS = array( 'status', 'scan', 'list', 'verify', 'get', 'show', 'info', 'export', 'preview', 'check', 'snippet', 'test' );

	/** Commands with NO action enum that are nonetheless pure inspection. */
	private const CLI_READ_ONLY_COMMANDS = array( 'xspeed health', 'xspeed support' );

	/**
	 * Compute the write profile for a generated command tool:
	 *   [ $write_bool, $write_actions ]
	 * where $write_actions is the list of action values that mutate state
	 * (empty when the tool has no action enum). $write_bool is the tool-level
	 * flag: true if ANY action writes (so read-only clients see it flagged),
	 * but per-action enforcement in invoke() still lets a read-only grant run
	 * the tool's read actions (e.g. `minify status` while `minify purge` is
	 * refused).
	 *
	 * @param string $command  Full command name.
	 * @param array  $synopsis Command synopsis.
	 * @return array{0:bool,1:string[],2:string[]} write flag, write actions, read actions
	 */
	/**
	 * Does THIS call mutate state, given the action the caller submitted?
	 *
	 * The tool-level `write` flag is true when ANY of a command's actions
	 * write, so read-only clients can see the tool is capable of mutating.
	 * Enforcing on that flag alone refuses the whole tool — which is how a
	 * read-only grant lost the ability to run `xspeed_minify status` even
	 * though only `purge` writes. `write_actions` records exactly which
	 * action values mutate; this is what reads it.
	 *
	 * Fails CLOSED in every ambiguous case. An action that isn't in the
	 * schema, an absent action, or a tool with no per-action profile all fall
	 * back to the coarse flag and are refused. A read-only grant may end up
	 * with less access than strictly necessary; it must never end up with
	 * more.
	 *
	 * @param array $tool The catalog entry.
	 * @param array $args The submitted arguments.
	 */
	private static function action_writes( array $tool, array $args ): bool {
		$write_actions = isset( $tool['write_actions'] ) && is_array( $tool['write_actions'] )
			? $tool['write_actions']
			: array();

		// No per-action profile — the coarse flag is all we have.
		if ( empty( $write_actions ) ) {
			return true;
		}

		// Present but not a scalar names no action at all, so it can't be
		// the declared no-action read either.
		if ( isset( $args['action'] ) && ! is_scalar( $args['action'] ) ) {
			return true;
		}
		$action = isset( $args['action'] ) && is_scalar( $args['action'] )
			? strtolower( trim( (string) $args['action'] ) )
			: '';

		// Only an action we positively recognise as read is allowed through.
		// Anything unknown is refused, so a future action added to a command
		// can't silently become callable under a read-only grant before it has
		// been classified. A call with no action passes only when the command
		// declares its default a read ('' => 'read'); otherwise the default
		// is unknown here and it counts as a write.
		$known = array_map(
			static function ( $a ) {
				return strtolower( trim( (string) $a ) );
			},
			isset( $tool['read_actions'] ) && is_array( $tool['read_actions'] ) ? $tool['read_actions'] : array()
		);

		return ! in_array( $action, $known, true );
	}

	private static function cli_write_profile( string $command, array $synopsis, $risk = null ): array {
		$declared = self::normalize_risk( $risk );
		if ( is_string( $declared ) ) {
			return array( 'read' !== $declared, array(), array() );
		}
		if ( is_array( $declared ) ) {
			$write_actions = array();
			$read_actions  = array();
			foreach ( $declared as $action => $level ) {
				if ( 'read' === $level ) {
					$read_actions[] = (string) $action;
				} elseif ( '' !== (string) $action ) {
					$write_actions[] = (string) $action;
				}
			}
			// A command whose every named action reads still writes on a call
			// with no action unless its default is declared a read.
			$write = ! empty( $write_actions ) || ! isset( $declared[''] ) || 'read' !== $declared[''];
			if ( empty( $write_actions ) && $write ) {
				// No per-action profile would make action_writes() refuse
				// every call; name the missing default instead.
				$write_actions = array( '' );
			}
			return array( $write, $write_actions, $read_actions );
		}

		// Undeclared (an add-on that predates `risk`): guess from the verbs.
		// Command with an action enum → classify each action.
		foreach ( $synopsis as $arg ) {
			if ( isset( $arg['type'], $arg['options'] ) && 'positional' === $arg['type'] && is_array( $arg['options'] ) ) {
				$write_actions = array();
				$read_actions  = array();
				foreach ( $arg['options'] as $opt ) {
					if ( in_array( strtolower( (string) $opt ), self::CLI_READ_VERBS, true ) ) {
						$read_actions[] = (string) $opt;
					} else {
						$write_actions[] = (string) $opt;
					}
				}
				return array( ! empty( $write_actions ), $write_actions, $read_actions );
			}
		}

		// No action enum: a small allow-list of pure-inspection commands is
		// read-only; everything else defaults to write (safe — a read-only
		// grant never mutates).
		$is_read = in_array( trim( $command ), self::CLI_READ_ONLY_COMMANDS, true );
		return array( ! $is_read, array(), array() );
	}

	/**
	 * Argument names a proxy in front of this server keeps for itself. The
	 * Hub picks the target with `site` and `workspace` and drops any tool
	 * whose schema uses either, so a CLI option with one of these names is
	 * published under the `mcp_name` its synopsis gives instead.
	 */
	public const RESERVED_ARGUMENT_NAMES = array( 'site', 'workspace' );

	/**
	 * Tool property => CLI option, for synopsis args that set `mcp_name`.
	 *
	 * @param array $synopsis Command synopsis.
	 * @return array<string,string>
	 */
	private static function cli_option_renames( array $synopsis ): array {
		$renames = array();
		foreach ( $synopsis as $arg ) {
			if ( isset( $arg['name'], $arg['mcp_name'] ) && 'positional' !== ( $arg['type'] ?? 'positional' ) && is_string( $arg['mcp_name'] ) && '' !== $arg['mcp_name'] ) {
				$renames[ $arg['mcp_name'] ] = (string) $arg['name'];
			}
		}
		return $renames;
	}

	/**
	 * A tool call's arguments with renamed options back under their CLI
	 * names. The CLI name itself is not accepted in place of the tool's.
	 *
	 * @param array                $tool_args Decoded tool arguments.
	 * @param array<string,string> $renames   cli_option_renames().
	 */
	private static function cli_options_from_tool( array $tool_args, array $renames ): array {
		foreach ( $renames as $cli ) {
			unset( $tool_args[ $cli ] );
		}
		foreach ( $renames as $tool => $cli ) {
			if ( array_key_exists( $tool, $tool_args ) ) {
				$tool_args[ $cli ] = $tool_args[ $tool ];
				unset( $tool_args[ $tool ] );
			}
		}
		return $tool_args;
	}

	/**
	 * Build the handler for a generated command tool. It maps the tool's
	 * arguments back to Cli_Bridge::run(): positional synopsis args (in order)
	 * become $args; everything else is passed as named options.
	 *
	 * @param string $command  Full command name.
	 * @param array  $synopsis Command synopsis.
	 * @return callable
	 */
	private static function cli_handler_for( string $command, array $synopsis ): callable {
		// Names of the positional args, in declared order.
		$positionals = array();
		foreach ( $synopsis as $arg ) {
			if ( isset( $arg['name'] ) && ( ! isset( $arg['type'] ) || 'positional' === $arg['type'] ) ) {
				$positionals[] = (string) $arg['name'];
			}
		}

		$renames = self::cli_option_renames( $synopsis );

		return static function ( array $tool_args ) use ( $command, $positionals, $renames ) {
			$args  = array();
			$assoc = self::cli_options_from_tool( $tool_args, $renames );
			// Pull positionals out (in order) into $args; the rest are options.
			// Stop at the first one missing, as a command line would: a gap
			// must not let a later value slide into the action's place. The
			// gates classify `action` as the first positional, so
			// `{id: "apply"}` with no action would otherwise run `apply`
			// after being judged a no-action call.
			$gap = false;
			foreach ( $positionals as $pname ) {
				$present = array_key_exists( $pname, $assoc ) && '' !== (string) $assoc[ $pname ];
				if ( ! $present ) {
					$gap = true;
				} elseif ( ! $gap ) {
					$args[] = (string) $assoc[ $pname ];
				}
				unset( $assoc[ $pname ] );
			}
			return Cli_Bridge::run( $command, $args, $assoc );
		};
	}

	/**
	 * The tool list in MCP `tools/list` shape.
	 *
	 * @return array<int, array{name:string, description:string, inputSchema:array}>
	 */
	public static function list(): array {
		$out = array();
		foreach ( self::catalog() as $name => $spec ) {
			if ( ! empty( $spec['hidden'] ) ) {
				continue;
			}
			$out[] = array(
				'name'        => $name,
				'description' => $spec['description'],
				'inputSchema' => $spec['inputSchema'],
				'annotations' => self::tool_annotations( (string) $name, $spec ),
				'_meta'       => array( 'xspeed' => self::tool_contract( $spec ) ),
			);
		}
		return $out;
	}

	/**
	 * The MCP hints clients and directories read: a title for people, and
	 * whether the tool only reads or may destroy something.
	 *
	 * @param string $name Tool name.
	 * @param array  $spec Catalog entry.
	 * @return array{title:string,readOnlyHint:bool,destructiveHint:bool}
	 */
	private static function tool_annotations( string $name, array $spec ): array {
		$write = ! empty( $spec['write'] );
		return array(
			'title'           => self::tool_title( $name, $spec ),
			'readOnlyHint'    => ! $write,
			'destructiveHint' => $write && self::spec_is_destructive( $spec ),
		);
	}

	/**
	 * What a proxy needs to enforce this tool exactly as invoke() does: the
	 * write flag, the actions a read-only grant may still run ('' is a call
	 * with no action), and the declared risk. The xSpeed Hub builds its tool
	 * list from this, so a new command reaches it with no Hub change.
	 *
	 * @param array $spec Catalog entry.
	 * @return array{write:bool,readActions:string[],destructive:bool,risk:mixed,configure:bool}
	 */
	private static function tool_contract( array $spec ): array {
		return array(
			'write'       => ! empty( $spec['write'] ),
			'readActions' => array_values( array_map( 'strval', (array) ( $spec['read_actions'] ?? array() ) ) ),
			'destructive' => self::spec_is_destructive( $spec ),
			'risk'        => $spec['risk'] ?? null,
			'configure'   => ! empty( $spec['configure'] ),
		);
	}

	/**
	 * Whether any call to this tool can be destructive or owner-only.
	 *
	 * @param array $spec Catalog entry.
	 */
	private static function spec_is_destructive( array $spec ): bool {
		if ( ! empty( $spec['destructive'] ) ) {
			return true;
		}
		$risk = $spec['risk'] ?? null;
		$levels = is_array( $risk ) ? array_values( $risk ) : array( $risk );
		return (bool) array_intersect( array( 'destructive', 'owner' ), $levels );
	}

	/**
	 * A short, sentence-case name for people: "get_cache_status" becomes
	 * "Get cache status", "xspeed_cache-404_status" becomes "Cache 404 status".
	 *
	 * @param string $name Tool name.
	 * @param array  $spec Catalog entry.
	 */
	private static function tool_title( string $name, array $spec ): string {
		if ( ! empty( $spec['title'] ) && is_string( $spec['title'] ) ) {
			return $spec['title'];
		}
		$words = 0 === strpos( $name, 'xspeed_' ) ? substr( $name, 7 ) : $name;
		return ucfirst( trim( (string) preg_replace( '/[\s_-]+/', ' ', $words ) ) );
	}

	/**
	 * Short fingerprint of the advertised catalog. A proxy that keeps a copy
	 * of tools/list compares it with the X-XSpeed-Tools header and fetches
	 * the list again when it changes: after an update, a module switched on
	 * or off, or an add-on activated.
	 */
	public static function catalog_hash(): string {
		static $hash = null;
		if ( null === $hash ) {
			$hash = substr( hash( 'sha256', (string) wp_json_encode( self::list() ) ), 0, 16 );
		}
		return $hash;
	}

	/**
	 * Headers every successful MCP response carries, so a proxy learns the
	 * plugin version and the catalog fingerprint from traffic it already
	 * sends.
	 *
	 * @return array<string,string>
	 */
	public static function catalog_headers(): array {
		return array(
			'X-XSpeed-Version' => defined( 'XSPEED_VERSION' ) ? (string) XSPEED_VERSION : '',
			'X-XSpeed-Tools'   => self::catalog_hash(),
		);
	}

	/**
	 * Invoke a tool by name with decoded arguments.
	 *
	 * Both doors (the JSON-RPC endpoint and the broker route) come through
	 * here, so this is where a credential the call carried is kept out of
	 * the reply. Several refusals name the tool, the action or the command
	 * line the caller sent, and a run_command line can hold `--key=…`
	 * (#975). The activity log does the same for its own copy in record().
	 *
	 * @param string $name Tool name.
	 * @param array  $args Decoded arguments.
	 * @return array|\WP_Error Result payload or error.
	 */
	public static function invoke( string $name, array $args ) {
		$secrets = Mcp_Activity_Log::secret_values( array( 'name' => $name ) + $args );
		$result  = self::dispatch( $name, $args );
		// Read after the call: a tool that saved a new secret must not
		// print it back either. (#1065)
		$secrets = Mcp_Activity_Log::with_stored_secrets( $secrets );

		if ( $result instanceof \WP_Error ) {
			return self::scrub_error( $result, $secrets );
		}

		return Mcp_Activity_Log::scrub_values( $result, $secrets );
	}

	/**
	 * A copy of $error with each of $secrets, and any inline credential
	 * flag's value, taken out of its messages and data.
	 *
	 * @param \WP_Error $error   The refusal.
	 * @param string[]  $secrets From Mcp_Activity_Log::secret_values().
	 */
	private static function scrub_error( \WP_Error $error, array $secrets ): \WP_Error {
		$text = static function ( string $message ) use ( $secrets ): string {
			return Mcp_Activity_Log::redact_text_in_message( (string) Mcp_Activity_Log::scrub_values( $message, $secrets ) );
		};
		$data = static function ( $value ) use ( $secrets ) {
			return null === $value ? null : Mcp_Activity_Log::scrub_values( $value, $secrets );
		};

		$code  = $error->get_error_code();
		$clean = new \WP_Error( $code, $text( (string) $error->get_error_message() ), $data( $error->get_error_data() ) );

		// A WP_Error rarely carries more than one code; keep any others too.
		if ( method_exists( $error, 'get_error_codes' ) ) {
			foreach ( $error->get_error_codes() as $other ) {
				if ( $other === $code ) {
					continue;
				}
				foreach ( $error->get_error_messages( $other ) as $message ) {
					$clean->add( $other, $text( (string) $message ) );
				}
				$other_data = $data( $error->get_error_data( $other ) );
				if ( null !== $other_data ) {
					$clean->add_data( $other_data, $other );
				}
			}
		}

		return $clean;
	}

	/**
	 * invoke() before its reply is scrubbed.
	 *
	 * @param string $name Tool name.
	 * @param array  $args Decoded arguments.
	 * @return array|\WP_Error Result payload or error.
	 */
	private static function dispatch( string $name, array $args ) {
		$catalog = self::catalog();

		/*
		 * Actions no MCP call may run, whatever scope it carries. Checked
		 * first: these commands are left out of tools/list, so an
		 * unknown-tool answer would hide the reason. A write grant does not
		 * unlock them either. `mcp rotate` run by the assistant revokes the
		 * credential the site owner handed out and returns the new one in
		 * the tool result; `privacy enable` records consent the owner never
		 * gave.
		 */
		$blocked = self::blocked_action( $name, $args );
		if ( '' !== $blocked ) {
			$error = new \WP_Error(
				'xspeed_mcp_blocked_action',
				sprintf(
					/* translators: %s: canonical "<command> <action>". */
					__( '"%s" cannot be run from an MCP tool call. The site owner can do it from the xSpeed dashboard or from WP-CLI on the server.', 'xspeed' ),
					$blocked
				),
				array( 'status' => 403 )
			);
			Mcp_Activity_Log::record( $name, $args, false, $error->get_error_message(), 'write', self::$channel );

			return $error;
		}

		if ( ! isset( $catalog[ $name ] ) ) {
			$error = new \WP_Error(
				'xspeed_mcp_unknown_tool',
				sprintf(
					/* translators: %s: tool name. */
					__( 'Unknown tool: %s', 'xspeed' ),
					$name
				),
				array( 'status' => 404 )
			);

			// A call for a tool that doesn't exist is still something that
			// happened to this site, and a run of them is the shape of a
			// probe. Recording it is the difference between a trail that
			// shows what was ATTEMPTED and one that only shows what
			// succeeded. Scope is unknowable here, so log the conservative
			// one rather than implying the attempt was read-only.
			Mcp_Activity_Log::record( $name, $args, false, $error->get_error_message(), 'write', self::$channel );

			return $error;
		}

		// Hidden tools are private broker stages, not undiscoverable public MCP
		// tools. Omitting one from tools/list is only presentation, so this
		// closes the JSON-RPC channel to them as well, returning the same 404 a
		// nonexistent name returns. Both entry paths set the channel before
		// every invoke, so a previous broker call cannot widen a later one.
		//
		// What this is NOT: a permission boundary. The broker REST route
		// authenticates with the SAME pairing token as the JSON-RPC route
		// (Mcp_Auth::permission and Mcp_Server::authorize both compare against
		// Mcp_Pairing::site_token()), so anyone holding that token — every
		// client the dashboard's connection recipes are written for — can call
		// a hidden tool by name on the broker route, and tell it from a
		// nonexistent one by the status. `hidden` keeps a tool off the
		// advertised surface and out of an OAuth grant's reach; it does not
		// make it safe for a pairing-token holder to run. Anything gated only
		// by `hidden` must be something that holder may already do.
		if ( ! empty( $catalog[ $name ]['hidden'] ) && 'broker' !== self::$channel ) {
			$error = new \WP_Error(
				'xspeed_mcp_unknown_tool',
				sprintf(
					/* translators: %s: tool name. */
					__( 'Unknown tool: %s', 'xspeed' ),
					$name
				),
				array( 'status' => 404 )
			);
			Mcp_Activity_Log::record( $name, $args, false, $error->get_error_message(), 'write', self::$channel );

			return $error;
		}

		// Scope enforcement: a read-only connection cannot invoke a tool that
		// mutates state. run_command is a gateway to the full CLI surface, so
		// it's treated as write regardless of the wrapped command. The active
		// credential's scope (pairing token OR OAuth access token) is carried
		// in self::$scope_override; it falls back to the pairing global for
		// callers that don't set a per-call scope.
		if ( ! empty( $catalog[ $name ]['write'] ) && self::is_read_only() && self::action_writes( $catalog[ $name ], $args ) ) {
			return new \WP_Error(
				'xspeed_mcp_read_only',
				sprintf(
					/* translators: %s: tool name. */
					__( 'This MCP connection is read-only; the "%s" tool changes state and is not permitted. Reconnect with write access to use it.', 'xspeed' ),
					$name
				),
				array( 'status' => 403 )
			);
		}

		/*
		 * A command that takes a credential (a licence key) needs the
		 * `configure` grant, the same one writing a credential setting needs.
		 * Resolved from the command rather than the tool name, so the
		 * run_command door is held to it too.
		 */
		$configure = self::configure_command( $name, $args );
		// A one-time grant from the connected service, valid for this exact
		// call, stands in for the scope. The command claims it when it runs.
		if ( '' !== $configure && ! self::can_configure() && ! self::grant_approves( array( 'name' => $configure ), $name, $args ) ) {
			$error = new \WP_Error(
				'xspeed_mcp_configure_required',
				sprintf(
					/* translators: %s: command name. */
					__( '"%s" takes a credential, so it needs the "configure" scope, which is off by default. Run it with WP-CLI on the server or from wp-admin. An MCP client gets this scope only if it asks for "configure" by name when it connects and an admin approves it.', 'xspeed' ),
					$configure
				),
				array( 'status' => 403 )
			);
			Mcp_Activity_Log::record( $name, $args, false, $error->get_error_message(), 'write', self::$channel );

			return $error;
		}

		// Before approval: a call the bridge will refuse must not ask the
		// owner, or use up an approval or a confirm token.
		$invalid = self::invalid_flags( $name, $args );
		if ( null !== $invalid ) {
			Mcp_Activity_Log::record( $name, $args, false, $invalid->get_error_message(), 'write', self::$channel );
			return $invalid;
		}

		/*
		 * Scan-before-clean, enforced at the dispatcher rather than in one
		 * handler.
		 *
		 * The guard used to live inside clean_database(). That protected a
		 * TOOL NAME, not the action: run_command("db", ["clean"]) reaches the
		 * same Cli_Bridge::run('db', ['clean']) with no token, no preview and
		 * no warning, and list_commands advertises the route to the assistant
		 * in plainer words ("Scan or clean WordPress bloat") than the tool
		 * that just refused it. Measured on a live site, that second door
		 * permanently destroyed 3,007 rows in a single call and reported
		 * success.
		 *
		 * Every tool passes through invoke(), so a confirmation checked here
		 * covers each door at once — including any future tool that wraps the
		 * same command. (#184)
		 */
		// Capabilities the command needs from whoever the call acts for on
		// multisite (Mcp_Principal). Empty on a single site.
		$caps = self::required_capabilities( $name, $args );

		$destructive = self::destructive_action( $name, $args );
		if ( ! empty( $destructive ) ) {
			/*
			 * A command can accept a one-time grant for one destructive
			 * action in place of the owner's click: the grant is a person's
			 * approval made on the connected service. Only the command's own
			 * declaration can say so, and it still claims the grant when it
			 * runs. Without one the call goes through approval as before.
			 */
			$granted   = self::grant_approves( $destructive, $name, $args );
			$approval  = ! $granted && Mcp_Approvals::required();
			$confirmed = null;

			/*
			 * With approval on, the site owner decides, not the caller. The
			 * approval is only LOOKED at here and claimed last, so a refusal
			 * further down (a stale database preview) doesn't use it up.
			 */
			if ( $approval ) {
				$approved = self::verify_approval( $args, $name, $destructive, false, null, $caps );
				if ( is_wp_error( $approved ) ) {
					Mcp_Activity_Log::record( $name, $args, false, $approved->get_error_message(), 'write', self::$channel );
					return $approved;
				}
			}

			// The database clean keeps its preview token either way: it seals
			// what the scan showed, which an approval alone does not. Without
			// approval, every destructive action falls back to the token.
			if ( ! $granted && ( ! $approval || self::PREVIEW_CONFIRMED_ACTION === self::canonical_action( $destructive ) ) ) {
				$confirmed = self::verify_confirm_token( $args, $name, $destructive );
				if ( is_wp_error( $confirmed ) ) {
					// The refusal message can carry a freshly minted token (see
					// confirm_required()); the log gets the redacted twin so a
					// live token is never persisted in wp_options twice over.
					Mcp_Activity_Log::record( $name, $args, false, self::loggable_error( $confirmed ), 'write', self::$channel );
					return $confirmed;
				}
			}

			if ( $approval ) {
				$claimed = self::verify_approval( $args, $name, $destructive, true, is_array( $confirmed ) ? $confirmed : null, $caps );
				if ( is_wp_error( $claimed ) ) {
					Mcp_Activity_Log::record( $name, $args, false, $claimed->get_error_message(), 'write', self::$channel );
					return $claimed;
				}
			}
			// Only a call that passed both claims may hand categories to the handler.
			if ( is_array( $confirmed ) ) {
				self::$confirmed_types = $confirmed;
			}
		}
		unset( $args['approval_id'] );

		/*
		 * On multisite, plugin and licence commands reach past this one site,
		 * so the person the call acts for must hold the capability: the
		 * approver when it was approved, else the credential's owner, or the
		 * grant key's owner when it carries a grant the command checks next.
		 */
		if ( array() !== $caps && ! Mcp_Principal::can( $caps, self::carries_grant( $name, $args ) ) ) {
			Mcp_Principal::end_call();
			$error = Mcp_Principal::refusal( $caps );
			Mcp_Activity_Log::record( $name, $args, false, $error->get_error_message(), 'write', self::$channel );
			return $error;
		}

		/*
		 * The token authorised the call; it is not an argument any handler
		 * takes. A generated command tool forwards every property it does not
		 * recognise as a positional straight to Cli_Bridge::run() as a CLI
		 * option, so leaving it in place would turn a correctly confirmed
		 * `xspeed_cfe` call into `--confirm_token=…` and an unknown-option
		 * failure: the gate satisfied and the action still unreachable, which
		 * is the same broken feature by a later route. Dropped for every tool,
		 * not just the gated ones, and dropped before the audit record so a
		 * live token is never written into the activity log.
		 */
		unset( $args['confirm_token'] );

		self::$dispatching = true;
		try {
			$result = call_user_func( $catalog[ $name ]['handler'], $args );

			// Audit every dispatched call — this is the record the admin
			// reads to answer "what did the assistant do to my site?".
			// Recorded here (not per-handler) so a new tool is covered the
			// moment it joins the catalog.
			[ $ok, $error ] = self::outcome( $result );

			$scope = empty( $catalog[ $name ]['write'] ) ? 'read' : 'write';

			Mcp_Activity_Log::record( $name, $args, $ok, $error, $scope, self::$channel );

			return $result;
		} finally {
			self::$dispatching     = false;
			self::$confirmed_types = null;
			Mcp_Principal::end_call();
		}
	}

	/**
	 * Read success/failure out of a handler result.
	 *
	 * Two failure shapes reach here. A handler that validates its own
	 * input returns WP_Error. A handler that delegates to Cli_Bridge gets
	 * back an ARRAY carrying `ok => false` plus `error`, because a
	 * `WP_CLI::error()` inside the shim is a controlled failure rather
	 * than an exception. Reading only the first shape logged every failed
	 * command — a refused purge, a Cloudflare call with no credentials —
	 * as a success.
	 *
	 * @param mixed $result Handler return value.
	 * @return array{0:bool,1:string}
	 */
	private static function outcome( $result ): array {
		if ( is_wp_error( $result ) ) {
			return array( false, $result->get_error_message() );
		}

		if ( is_array( $result ) && array_key_exists( 'ok', $result ) && ! $result['ok'] ) {
			$error = isset( $result['error'] ) ? (string) $result['error'] : '';
			return array( false, '' === $error ? 'Command reported failure.' : $error );
		}

		return array( true, '' );
	}

	/** @var string Transport that carried the current call (for the audit log). */
	private static $channel = 'mcp';

	/**
	 * Name the transport for subsequent invokes — the JSON-RPC endpoint and
	 * the hosted-broker REST routes share this catalog, and the audit trail
	 * should say which one a call arrived on.
	 */
	public static function set_channel( string $channel ): void {
		self::$channel = '' === $channel ? 'mcp' : $channel;
	}

	/** @var bool True while an MCP tool handler is executing. */
	private static $dispatching = false;

	/**
	 * The categories the verified confirm_token covers, handed from invoke()
	 * to clean_database(). Set on verify, cleared when read.
	 *
	 * @var string[]|null
	 */
	private static $confirmed_types = null;

	/**
	 * True while a tool call is being dispatched — lets deeper layers
	 * (e.g. the settings change-log) attribute a mutation to MCP.
	 */
	public static function in_dispatch(): bool {
		return self::$dispatching;
	}

	/*
	 * Handlers — thin proxies to the Free engine. Each takes decoded tool
	 * arguments and returns an array payload (or WP_Error on bad input).
	 */

	/**
	 * Cache status, stats, and detected server.
	 *
	 * `site_icon` is the Site Icon set under Appearance, or '' when none is
	 * set. The Hub shows it beside the site's name. Asking the site for
	 * /favicon.ico instead failed on nginx hosts, which answer .ico
	 * requests as static files and never reach WordPress.
	 *
	 * @param array $args Unused.
	 * @return array
	 */
	public static function get_cache_status( array $args ) {
		unset( $args );
		$opts = Settings::get();
		return array(
			'cache_enabled' => (bool) ( $opts['cache_enabled'] ?? false ),
			'stats'         => Cache::get_stats(),
			'server'        => Server::type(),
			'site_icon'     => (string) get_site_icon_url( 64 ),
		);
	}

	/**
	 * Facts about this site and install, stated explicitly.
	 *
	 * The Hub's fleet dashboard needed two things no tool reported directly.
	 * It had been INFERRING Pro's presence from `list_modules` — "any entry
	 * with tier: pro" — which works only because the registry returns just
	 * available modules. That is an inference riding an implementation
	 * detail, and it breaks the day a Pro install registers zero Pro modules.
	 *
	 * `pro_active` is "the Pro plugin is loaded and API-compatible";
	 * `licensed` is a separate question, since Pro can be active but
	 * unlicensed (its modules then boot but their settings are locked). Both
	 * are reported so a consumer never has to guess which one it wanted.
	 * (#146)
	 *
	 * @param array $args Unused.
	 * @return array
	 */
	/**
	 * Is Pro licensed right now?
	 *
	 * Resolved through the `xspeed_module_descriptor` filter — the one Pro
	 * actually registers — by running a minimal Pro descriptor through it and
	 * reading back the `locked` flag Pro sets when the licence is inactive.
	 *
	 * `license` is deliberately not used as the probe slug: Pro exempts that
	 * module from locking so an expired site can still reach the screen where
	 * a new key is entered, so it would always come back unlocked.
	 */
	private static function pro_licensed(): bool {
		$probe = apply_filters(
			'xspeed_module_descriptor',
			array(
				'slug' => '__license_probe__',
				'tier' => 'pro',
			),
			null
		);

		return empty( $probe['locked'] );
	}

	public static function get_site_info( array $args ) {
		unset( $args );

		$pro_active = Tier_Registry::pro_active();

		return array(
			'pro_active'     => $pro_active,
			'pro_version'    => defined( 'XSPEED_PRO_VERSION' ) ? (string) constant( 'XSPEED_PRO_VERSION' ) : null,
			// Distinct from pro_active: Pro can be installed and running
			// while its license is expired or absent.
			//
			// NOT `apply_filters( 'xspeed_pro_licensed', true )`. That hook is
			// only ever APPLIED by Pro as an override point — no released
			// version registers it — so with nothing listening the `true`
			// default stood and this reported `licensed: true` on a fully
			// revoked licence: the exact misreport the tool exists to
			// eliminate. (QA blocker on #158)
			//
			// Ask the question the dashboard asks instead. Pro DOES register
			// `xspeed_module_descriptor` and stamps `locked => 'license'` on
			// every Pro entry when the licence is inactive, so reading that
			// back is a real signal, and it cannot drift from what the panel
			// shows because it IS what the panel shows.
			'licensed'       => $pro_active ? self::pro_licensed() : false,
			'plugin_version' => defined( 'XSPEED_VERSION' ) ? (string) constant( 'XSPEED_VERSION' ) : null,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'server'         => Server::type(),
			'multisite'      => is_multisite(),
			'addons'         => self::addon_licences(),
		);
	}

	/** Most add-on entries `get_site_info` reports. */
	private const MAX_ADDONS = 20;

	/** Longest licence status kept. The library's statuses are short slugs. */
	private const MAX_ADDON_STATUS_LENGTH = 40;

	/**
	 * Where an add-on's stored answer came from (#336). `server`: the licence
	 * server answered at `verified_at`. `cache`: a stored server answer still
	 * inside its cache life. `stale`: that cache is gone and only the stored
	 * status is left. `local`: decided on the site, such as a grace period.
	 */
	private const ADDON_SOURCES = array( 'server', 'cache', 'stale', 'local' );

	/**
	 * The licence state of each separately licensed add-on, keyed by slug.
	 *
	 * Free cannot know which add-ons exist, so it asks. An add-on answers from
	 * the licence state it has stored. Callers poll this tool, and a
	 * licence-server round trip here would make every call wait on it.
	 *
	 * Always an object, `{}` when nothing answers. An empty PHP array encodes
	 * as `[]`, and a consumer reading `addons.some_slug` should not have to
	 * handle a list as well.
	 *
	 * @return object Slug => `{licensed, status, verified_at, source, grace_ends_at, expires_at}`.
	 */
	private static function addon_licences(): object {
		/**
		 * Filter: xspeed_site_info_addons
		 *
		 * Licence state for add-ons sold separately, reported by the
		 * `get_site_info` MCP tool. Seeded empty; add your own entry and
		 * return the array:
		 *
		 *     $addons['my_addon'] = array( 'licensed' => true, 'status' => 'valid' );
		 *
		 * `licensed` is whether the add-on may run. `status` is the licence
		 * status as stored, or null when no key is stored. Three optional
		 * fields say how far to trust that: `verified_at` (unix seconds the
		 * licence server last answered), `source` (`server`, `cache`, `stale`
		 * or `local`) and `grace_ends_at` (unix seconds a local grace period
		 * ends). `expires_at` is when the stored licence expires, null for a
		 * lifetime licence or when it is not known. Read stored state only, never the licence server. Keys go
		 * through sanitize_key(), statuses are trimmed to short slugs, an
		 * unknown source or a non-positive time becomes null, and any other
		 * field is dropped.
		 *
		 * @param array $addons Entries gathered so far, keyed by slug.
		 */
		try {
			$raw = apply_filters( 'xspeed_site_info_addons', array() );
		} catch ( \Throwable $e ) {
			// A broken add-on costs the add-on entries, not the whole tool.
			// The other facts are still true and the caller still needs them.
			// Pop our hook off the stack the throw left it on, for the reason
			// Pro_Audit::contributed() gives.
			if ( isset( $GLOBALS['wp_current_filter'] )
				&& is_array( $GLOBALS['wp_current_filter'] )
				&& end( $GLOBALS['wp_current_filter'] ) === 'xspeed_site_info_addons' ) {
				array_pop( $GLOBALS['wp_current_filter'] );
			}
			return (object) array();
		}

		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $slug => $entry ) {
			if ( count( $out ) >= self::MAX_ADDONS ) {
				break;
			}
			if ( ! is_string( $slug ) || ! is_array( $entry ) ) {
				continue;
			}
			$slug = sanitize_key( $slug );
			if ( '' === $slug || isset( $out[ $slug ] ) ) {
				continue;
			}

			$status = $entry['status'] ?? null;
			$status = is_string( $status )
				? substr( sanitize_key( $status ), 0, self::MAX_ADDON_STATUS_LENGTH )
				: '';

			$source = $entry['source'] ?? null;

			$out[ $slug ] = array(
				'licensed'      => (bool) ( $entry['licensed'] ?? false ),
				// An empty status says nothing a null does not, and two ways
				// of saying "none" is one more case for every consumer.
				'status'        => '' === $status ? null : $status,
				// Always present, null when unknown: reporting reads a missing
				// verification as unknown, never as verified (#336).
				'verified_at'   => self::addon_time( $entry['verified_at'] ?? null ),
				'source'        => is_string( $source ) && in_array( $source, self::ADDON_SOURCES, true ) ? $source : null,
				'grace_ends_at' => self::addon_time( $entry['grace_ends_at'] ?? null ),
				'expires_at'    => self::addon_time( $entry['expires_at'] ?? null ),
			);
		}

		return (object) $out;
	}

	/** A positive whole number of unix seconds, or null. */
	private static function addon_time( $value ): ?int {
		return is_int( $value ) && $value > 0 ? $value : null;
	}

	/**
	 * All registered module descriptors.
	 *
	 * @param array $args Unused.
	 * @return array
	 */
	public static function list_modules( array $args ) {
		unset( $args );
		return Admin::modules_payload();
	}

	/**
	 * Run the optimization autopilot.
	 *
	 * A thin wrapper: everything — the plan, the verification, the revert —
	 * lives in Optimize_Runner, so the CLI and this tool cannot drift into
	 * making different decisions about the same site.
	 *
	 * @param array<string,mixed> $args Tool arguments.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function optimize_site( array $args = array() ) {
		// `(bool) "false"` is true, which made a real run a dry run.
		$dry_run = array_key_exists( 'dry_run', $args ) ? Cli_Bridge::flag_value( $args['dry_run'] ) : false;
		if ( null === $dry_run ) {
			return new \WP_Error(
				'xspeed_mcp_invalid_flag',
				sprintf(
					/* translators: %s: option name. */
					__( 'The "%s" option takes true or false.', 'xspeed' ),
					'dry_run'
				),
				array( 'status' => 400 )
			);
		}
		$run = array(
			'aggressiveness' => (string) ( $args['aggressiveness'] ?? 'standard' ),
			'dry_run'        => $dry_run,
			'measure_score'  => (string) ( $args['measure_score'] ?? 'auto' ),
		);

		// Tuning arguments are forwarded ONLY when present, and are not
		// understood by Free — a listener on `xspeed_optimize_report` reads
		// them from that filter's `$context`. Passing them through rather
		// than naming them in the array above is deliberate: this handler
		// builds an explicit whitelist, so an argument it does not list is
		// silently dropped. A caller asking to reach a score would have got a
		// single pass and a success response — wrong behaviour with no error,
		// which is the expensive kind to diagnose.
		foreach ( array( 'target_score', 'max_rounds' ) as $key ) {
			if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) ) {
				$run[ $key ] = (int) $args[ $key ];
			}
		}

		return \XSpeed\Optimize_Runner::run( $run );
	}

	/**
	 * Before/after cache benchmark timings.
	 *
	 * @param array $args Unused.
	 * @return array
	 */
	public static function run_benchmark( array $args ) {
		unset( $args );
		return Cache_Benchmark::run();
	}

	/**
	 * Personalized Pro-feature suggestions for this site.
	 *
	 * @param array $args Unused.
	 * @return array
	 */
	public static function get_pro_audit( array $args ) {
		unset( $args );
		return array( 'suggestions' => Pro_Audit::run() );
	}

	/**
	 * Purge the cache by type.
	 *
	 * @param array $args { type?:string } — one of PURGE_TYPES; default all.
	 * @return array|\WP_Error
	 */
	public static function purge_cache( array $args ) {
		$type = isset( $args['type'] ) ? (string) $args['type'] : 'all';
		if ( '' === $type ) {
			$type = 'all';
		}
		if ( ! in_array( $type, self::PURGE_TYPES, true ) ) {
			return new \WP_Error(
				'xspeed_mcp_bad_type',
				sprintf(
					/* translators: %s: comma-separated list of valid purge types. */
					__( 'Invalid purge type. Expected one of: %s', 'xspeed' ),
					implode( ', ', self::PURGE_TYPES )
				),
				array( 'status' => 400 )
			);
		}
		// Named source, not the default "manual": the purge log's whole job
		// is to let an admin see that the cache cleared because an assistant
		// asked, not because someone clicked.
		$cause = __( 'AI assistant', 'xspeed' );

		/*
		 * `page`, `assets` and `rest` are fine-grained slices of the local
		 * sweep with no target of their own, and they predate this tool's
		 * per-store report — an assistant asking for `page` means the HTML,
		 * not the HTML plus the minified bundles plus every purge listener.
		 * They stay on purge_type() so their meaning does not change under
		 * callers already relying on it.
		 *
		 * Everything else routes through the runner — the same core function
		 * the CLI and the REST callback use — so an assistant told "cache
		 * cleared" is reading the same per-store verdict a human would get,
		 * including a Cloudflare zone that refused the purge.
		 */
		if ( in_array( $type, array( 'page', 'assets', 'rest' ), true ) ) {
			return array(
				'purged' => $type,
				'count'  => Cache::purge_type( $type, $cause ),
				'ok'     => Cache::purge_type_complete( $type ),
				'stats'  => Cache::get_stats(),
			);
		}

		$report = \XSpeed\Purge_Runner::run( array( $type ), $cause );
		$count  = 0;
		foreach ( $report['types'] as $row ) {
			$count += (int) $row['entries'];
		}

		return array(
			'purged' => $type,
			'count'  => $count,
			'ok'     => $report['ok'],
			'report' => $report['types'],
			'stats'  => Cache::get_stats(),
		);
	}

	/**
	 * Enable or disable page caching.
	 *
	 * @param array $args { enabled:bool }.
	 * @return array|\WP_Error
	 */
	public static function toggle_cache( array $args ) {
		if ( ! array_key_exists( 'enabled', $args ) ) {
			return new \WP_Error(
				'xspeed_mcp_missing_enabled',
				__( 'The "enabled" parameter is required (true or false).', 'xspeed' ),
				array( 'status' => 400 )
			);
		}
		$enabled = rest_sanitize_boolean( $args['enabled'] );
		$install = Cache::toggle( $enabled );

		// Persist cache_enabled the same way the Free /cache/toggle route
		// does (class-rest-api.php:235) — Cache::toggle handles the drop-in
		// + wp-config; Settings owns the option flag.
		//
		// From the RESULT, not from $enabled: toggle() refuses to enable when
		// another caching plugin owns the drop-in, and writing the requested
		// value regardless left the site reporting a cache it had not
		// installed — over MCP, with no human reading the response.

		return array(
			'cache_enabled'  => $install['enabled'],
			'blocked'        => ! empty( $install['blocked'] ),
			'blocked_reason' => $install['blocked_reason'] ?? null,
			'install_state'  => $install,
			'stats'          => Cache::get_stats(),
		);
	}

	/**
	 * Is this module reachable over MCP right now?
	 *
	 * Mirrors SettingsModule::module_reachable(). Registration is not
	 * enough: Module_Registry::available() only asks whether Pro is LOADED,
	 * not whether it is LICENSED, so an unlicensed Pro site had every Pro
	 * module readable and writable over MCP while the dashboard showed it
	 * locked — reachable by any agent holding a write token. (QA M2)
	 *
	 * The licence answer comes through the `xspeed_module_descriptor` filter
	 * Pro registers, so Free never names a Pro class. (NOT
	 * `xspeed_pro_licensed` — Pro only ever APPLIES that one as an override
	 * and nothing listens to it, so gating on it silently passed everything.)
	 * `license` is exempt for the same reason Pro exempts it: locking it
	 * would remove the only surface that can fix an expired licence.
	 */
	private static function settings_module_reachable( string $slug ): bool {
		return Settings_Manager::is_reachable( $slug );
	}

	/**
	 * Read a module's schema-validated settings.
	 *
	 * @param array $args { module:string }.
	 * @return array|\WP_Error
	 */
	public static function get_settings( array $args ) {
		$module = isset( $args['module'] ) ? (string) $args['module'] : '';
		if ( '' === $module ) {
			return new \WP_Error(
				'xspeed_mcp_missing_module',
				__( 'The "module" parameter is required.', 'xspeed' ),
				array( 'status' => 400 )
			);
		}
		if ( ! self::settings_module_reachable( $module ) ) {
			return new \WP_Error(
				'xspeed_mcp_unknown_module',
				sprintf(
					/* translators: %s: module slug. */
					__( 'Unknown module "%s".', 'xspeed' ),
					$module
				),
				array( 'status' => 404 )
			);
		}
		/**
		 * Filter the get_settings MCP payload for one module.
		 *
		 * Lets the module that owns the settings attach state the stored
		 * values alone cannot express — a toggle that is on but resolves to
		 * no effect on this host (Brotli without ngx_brotli), a configured
		 * generator that has never succeeded. Free never names Pro classes,
		 * so this seam is how a Pro module reaches the response an agent
		 * reads.
		 *
		 * @param array<string,mixed> $payload The response: module + settings.
		 * @param string              $module  Module slug.
		 * @param string              $action  'get' here; 'update' on writes.
		 */
		return apply_filters(
			'xspeed_mcp_settings_payload',
			array(
				'module'   => $module,
				// Public view — secret fields masked. An MCP agent must never be able
				// to read stored credentials back in plaintext. (#115)
				'settings' => Settings_Manager::get_public( $module ),
			),
			$module,
			'get'
		);
	}

	/**
	 * Update a module's settings (schema-validated), or several modules at
	 * once with a settings patch.
	 *
	 * @param array $args { module:string, values:array } or { patch:array }.
	 * @return array|\WP_Error
	 */
	public static function update_settings( array $args ) {
		if ( isset( $args['patch'] ) ) {
			return self::update_settings_patch( $args );
		}

		$module = isset( $args['module'] ) ? (string) $args['module'] : '';
		$values = $args['values'] ?? null;
		if ( '' === $module ) {
			return new \WP_Error(
				'xspeed_mcp_missing_module',
				__( 'The "module" parameter is required.', 'xspeed' ),
				array( 'status' => 400 )
			);
		}
		if ( ! is_array( $values ) ) {
			return new \WP_Error(
				'xspeed_mcp_bad_values',
				__( 'The "values" parameter must be an object of setting keys.', 'xspeed' ),
				array( 'status' => 400 )
			);
		}

		$result = Settings_Manager::save( array( $module => $values ), self::settings_write_policy() );
		$entry  = $result['modules'][ $module ];
		if ( ! $entry['ok'] ) {
			return self::settings_refusal_error( $module, $entry['code'], $entry['data'] );
		}
		return self::settings_payload( $module, $entry['settings'] );
	}

	/**
	 * `update_settings` with a settings patch: every module is checked before
	 * anything is written, and one refusal means nothing is written.
	 *
	 * @param array $args { patch:array }.
	 * @return array|\WP_Error
	 */
	private static function update_settings_patch( array $args ) {
		if ( isset( $args['module'] ) || isset( $args['values'] ) ) {
			return new \WP_Error(
				'xspeed_mcp_bad_patch',
				__( 'Pass either "module" and "values", or "patch", not both.', 'xspeed' ),
				array( 'status' => 400 )
			);
		}
		$patch = $args['patch'];
		if ( ! Settings_Manager::is_patch( $patch ) ) {
			return new \WP_Error(
				'xspeed_mcp_bad_patch',
				__( 'The "patch" parameter must be an object of module slugs, each holding an object of setting keys.', 'xspeed' ),
				array( 'status' => 400 )
			);
		}

		$result = Settings_Manager::save( $patch, self::settings_write_policy( true ) );
		if ( ! $result['ok'] ) {
			$parts   = array();
			$modules = array();
			foreach ( $result['modules'] as $slug => $entry ) {
				if ( $entry['ok'] ) {
					continue;
				}
				$error            = self::settings_refusal_error( (string) $slug, $entry['code'], $entry['data'] );
				// The batch message already opens with "Nothing was saved.", so a
				// module's own "nothing was written" would say it twice (QA on
				// 1.4.9). A schema refusal gives its reasons alone.
				$parts[]          = $slug . ': ' . ( self::is_inspect_report( $entry['data'] )
					? self::inspect_reasons( (string) $slug, $entry['data'] )
					: preg_replace( '/^Nothing was saved\.\s*/', '', $error->get_error_message() ) );
				$modules[ $slug ] = array(
					'code'    => $error->get_error_code(),
					'message' => $error->get_error_message(),
					'data'    => $error->get_error_data(),
				);
			}
			return new \WP_Error(
				'xspeed_settings_refused',
				sprintf(
					/* translators: %s: each refused module with its reason. */
					__( 'Nothing was saved. %s', 'xspeed' ),
					implode( ' | ', $parts )
				),
				array(
					'status'  => 400,
					'modules' => $modules,
				)
			);
		}

		$out = array();
		foreach ( $result['modules'] as $slug => $entry ) {
			$out[ $slug ] = self::settings_payload( (string) $slug, $entry['settings'] );
		}
		return array( 'modules' => $out );
	}

	/**
	 * The checks an MCP settings write runs, in the order it has always run
	 * them.
	 *
	 * @param bool $patch Whether this is a multi-module patch.
	 * @return array<string,mixed> A Settings_Manager::save() policy.
	 */
	private static function settings_write_policy( bool $patch = false ): array {
		// On multisite, settings written into files every site shares need a
		// network administrator behind the call (#1057).
		$checks = array( 'reachable', 'network' );
		// A patch refuses turning on a feature an active plugin refuses, as
		// the REST batch does (IMPLEMENTATION.md §6.2). A single-module write
		// does not check conflicts, as before.
		if ( $patch ) {
			$checks[] = 'conflict';
		}
		// Writing credentials over MCP requires the explicit `configure` grant,
		// off by default even for a write-scoped connection, so an agent can't
		// silently repoint the Cloudflare/object-cache backend at an attacker
		// endpoint. (Settings_Manager::update also strips these as a backstop
		// covering the run_command → CLI path.) (#116) #116 gated only the
		// secret fields, so a write-only token could still change the Redis
		// host, port or database; the `configure` check covers those too. (#920)
		if ( ! self::can_configure() ) {
			$checks[] = 'configure';
		}
		// Consent fields can be withdrawn over MCP but never granted.
		// Settings_Manager::update() drops them as the backstop; say so here
		// instead of reporting a save that silently skipped the field.
		$checks[] = 'consent';
		// A field another setting holds (Settings_Manager::managed()). update()
		// drops the write as a backstop, which would return success over a
		// partial save, so refuse the whole request here, as REST and the CLI
		// do. An echo of the held value is not a change and passes.
		$checks[] = 'managed';
		// The Pro licence WRITE gate. The reachability check above hides locked
		// Pro modules, but that is a VISIBILITY check answered by the
		// `xspeed_module_descriptor` filter, which drifts the moment Pro changes
		// how it flags `locked`. This asks the write gate itself, the same one
		// REST consults via Module::update_settings(). With only the descriptor
		// check, this handler wrote `enabled: false -> true` to a module whose
		// is_license_locked() was true. (#185)
		$checks[] = 'license';
		// An agent cannot tell a silent no-op from a real write, so refuse
		// instead of returning a success payload. update() drops an
		// out-of-schema key, keeps the stored value for a rejected one (#206),
		// and drops a field pinned by a wp-config.php constant (#398).
		$checks[] = 'inspect';
		// The module's own test, last. Object Cache tries a changed
		// connection while the cache is on and refuses one the server does
		// not accept, the same as REST and the CLI. (#692)
		$checks[] = 'module';

		return array(
			'mode'        => 'strict',
			'checks'      => $checks,
			/* translators: %s: module slug. */
			'license_log' => __( 'Refused an MCP settings write to the Pro module "%s" — no valid license.', 'xspeed' ),
			'refuse'      => array( 'unknown', 'invalid', 'locked' ),
			'write'       => 'update',
		);
	}

	/**
	 * The response for one module's successful write.
	 *
	 * @param array<string,mixed> $settings What update() returned: the public
	 *                                      view, so a written secret isn't
	 *                                      echoed back. (#115)
	 * @return array<string,mixed>
	 */
	private static function settings_payload( string $module, array $settings ): array {
		/**
		 * Filter the update_settings MCP payload for one module.
		 *
		 * The write path's twin of the get filter above — this is where a
		 * module can say "stored, but inert on this host" in the same
		 * response that reports the write, instead of returning a plain
		 * success an agent relays as "enabled". Documented in
		 * docs/guides/hooks-and-filters.md.
		 *
		 * @param array<string,mixed> $payload The response: module + settings.
		 * @param string              $module  Module slug.
		 * @param string              $action  'update' here; 'get' on reads.
		 */
		return apply_filters(
			'xspeed_mcp_settings_payload',
			array(
				'module'   => $module,
				'settings' => $settings,
			),
			$module,
			'update'
		);
	}

	/**
	 * The WP_Error for a module that Settings_Manager::save() refused.
	 *
	 * @param string              $module Module slug.
	 * @param string              $code   save() refusal code.
	 * @param array<string,mixed> $data   save() refusal data.
	 */
	private static function settings_refusal_error( string $module, string $code, array $data ): \WP_Error {
		if ( 'module_refused' === $code && ( $data['error'] ?? null ) instanceof \WP_Error ) {
			return $data['error'];
		}
		switch ( $code ) {
			case 'unknown_module':
				return new \WP_Error(
					'xspeed_mcp_unknown_module',
					sprintf(
						/* translators: %s: module slug. */
						__( 'Unknown module "%s".', 'xspeed' ),
						$module
					),
					array( 'status' => 404 )
				);

			case 'conflict':
				return new \WP_Error(
					'xspeed_conflict_refused',
					(string) $data['reason'],
					array(
						'status' => 409,
						'field'  => (string) $data['field'],
					)
				);

			case 'secret_fields':
			case 'configure_fields':
				return new \WP_Error(
					'xspeed_mcp_configure_required',
					sprintf(
						/* translators: 1: comma-separated field names, 2: module slug. */
						__( 'Writing credential or connection fields (%1$s) on "%2$s" needs the "configure" scope, which is off by default. Set them in the xSpeed dashboard. WP-CLI on the server can also set connection fields and some credentials. An MCP client gets this scope only if it asks for "configure" by name when it connects and an admin approves it.', 'xspeed' ),
						implode( ', ', (array) $data['fields'] ),
						$module
					),
					array(
						'status'         => 403,
						'refused_fields' => $data['fields'],
					)
				);

			case 'network_shared':
				return Mcp_Principal::network_refusal(
					sprintf(
						/* translators: %s: module slug. */
						__( 'a change to the "%s" settings', 'xspeed' ),
						$module
					),
					__( 'These settings are written into files every site of the network reads.', 'xspeed' )
				);

			case 'consent_grant':
				return new \WP_Error(
					'xspeed_mcp_consent_owner_only',
					sprintf(
						/* translators: 1: comma-separated field names, 2: module slug. */
						__( 'Turning on %1$s in "%2$s" records the site owner\'s consent, so it can\'t be done from an MCP tool call. The owner can turn it on from the xSpeed dashboard. Turning it off is allowed.', 'xspeed' ),
						implode( ', ', (array) $data['fields'] ),
						$module
					),
					array(
						'status'         => 403,
						'refused_fields' => $data['fields'],
					)
				);

			case 'managed':
				$pairs = array();
				foreach ( (array) $data['fields'] as $field => $by ) {
					$pairs[] = $field . ' (' . $by . ')';
				}
				return new \WP_Error(
					'xspeed_setting_managed',
					sprintf(
						/* translators: %s: comma-separated list of "field (setting that holds it)" pairs. */
						__( 'These settings are held by another setting and cannot be changed here: %s. Turn that setting off to change them.', 'xspeed' ),
						implode( ', ', $pairs )
					),
					array(
						'status'         => 409,
						'refused_fields' => $data['fields'],
					)
				);

			case 'license_locked':
				return new \WP_Error(
					'xspeed_license_required',
					sprintf(
						/* translators: %s: module slug. */
						__( '"%s" is a Pro module and this site has no active license, so the write was refused. Nothing was changed.', 'xspeed' ),
						$module
					),
					array(
						'status' => 403,
						'module' => $module,
					)
				);
		}
		return self::inspect_error( $module, $data );
	}

	/**
	 * Why each refused key was refused, without the "nothing was written"
	 * lead-in, so a batch refusal can name them under its own.
	 *
	 * @param string              $module Module slug.
	 * @param array<string,mixed> $report Settings_Manager::inspect_input() report.
	 */
	private static function inspect_reasons( string $module, array $report ): string {
		$parts = array();
		// A field pinned by a wp-config.php constant cannot be written. Say so
		// rather than returning a success the agent relays as "changed" over a
		// write that update() would silently drop. (#398)
		foreach ( $report['locked'] as $key ) {
			$spec     = ( Module_Registry::get( $module ) ? Module_Registry::get( $module )->settings_schema()[ $key ] ?? array() : array() );
			$constant = Settings_Manager::effective_constant( $module, $key, is_array( $spec ) ? $spec : array() );
			$parts[]  = sprintf(
				/* translators: 1: setting key, 2: wp-config.php constant name. */
				__( '"%1$s" is defined in wp-config.php as %2$s and cannot be changed here', 'xspeed' ),
				$key,
				(string) $constant
			);
		}
		foreach ( $report['unknown'] as $key ) {
			$detail = sprintf(
				/* translators: 1: setting key, 2: module slug. */
				__( '"%1$s" is not a setting of module "%2$s"', 'xspeed' ),
				$key,
				$module
			);
			$hint = Settings_Manager::hint_for_unknown_key( $key );
			if ( '' !== $hint ) {
				$detail .= ' — ' . $hint;
			} else {
				$near = Settings_Manager::did_you_mean( $module, $key );
				if ( ! empty( $near ) ) {
					$detail .= sprintf(
						/* translators: %s: comma-separated setting names. */
						__( ' — did you mean: %s?', 'xspeed' ),
						implode( ', ', $near )
					);
				}
			}
			$parts[] = $detail;
		}
		foreach ( $report['invalid'] as $key ) {
			$parts[] = sprintf(
				/* translators: %s: setting key. */
				__( '"%s" was rejected by the schema (wrong type, or outside the allowed range/options)', 'xspeed' ),
				$key
			);
		}

		return implode( '; ', $parts );
	}

	/** Whether save() refusal data is a Settings_Manager::inspect_input() report. */
	private static function is_inspect_report( $data ): bool {
		return is_array( $data ) && isset( $data['unknown'], $data['invalid'], $data['locked'] );
	}

	/**
	 * The refusal for a settings payload carrying keys that would be silently
	 * dropped.
	 *
	 * @param string              $module Module slug.
	 * @param array<string,mixed> $report Settings_Manager::inspect_input() report.
	 */
	private static function inspect_error( string $module, array $report ): \WP_Error {
		$reasons = self::inspect_reasons( $module, $report );
		return new \WP_Error(
			'xspeed_settings_refused',
			sprintf(
				/* translators: 1: module slug, 2: reasons. */
				__( 'Refused to update %1$s — nothing was written. %2$s', 'xspeed' ),
				$module,
				$reasons
			),
			array(
				'status'          => 400,
				'refused_unknown' => $report['unknown'],
				'refused_invalid' => $report['invalid'],
				'refused_locked'  => $report['locked'],
				'would_apply'     => $report['applied'],
			)
		);
	}

	/**
	 * List every command run_command can invoke (the full CLI surface).
	 *
	 * @param array $args Unused.
	 * @return array
	 */
	public static function list_commands( array $args ) {
		unset( $args );
		$commands = array_values(
			array_filter(
				Cli_Bridge::catalog(),
				static function ( $entry ) {
					return ! self::command_fully_blocked( (string) ( $entry['command'] ?? '' ) );
				}
			)
		);
		return array( 'commands' => $commands );
	}

	/**
	 * Run any registered xSpeed command via the CLI bridge.
	 *
	 * @param array $args { command:string, args?:array, options?:array }.
	 * @return array|\WP_Error
	 */
	public static function run_command( array $args ) {
		$command = isset( $args['command'] ) ? (string) $args['command'] : '';
		if ( '' === $command ) {
			return new \WP_Error(
				'xspeed_mcp_missing_command',
				__( 'The "command" parameter is required.', 'xspeed' ),
				array( 'status' => 400 )
			);
		}
		$positional = isset( $args['args'] ) && is_array( $args['args'] ) ? $args['args'] : array();
		$options    = isset( $args['options'] ) && is_array( $args['options'] ) ? $args['options'] : array();
		return Cli_Bridge::run( $command, $positional, $options );
	}

	/* --------------------------------------------------------------------- */
	/* Promoted action handlers — typed wrappers over Cli_Bridge.            */
	/* Delegating to the bridge lets a Free tool drive a Pro action (psi,    */
	/* ccss) with no cross-repo class reference, and keeps zero drift.       */
	/* --------------------------------------------------------------------- */

	/**
	 * Purge the Cloudflare edge cache.
	 *
	 * @param array $args Unused.
	 * @return array|\WP_Error
	 */
	public static function purge_cloudflare( array $args ) {
		unset( $args );
		return Cli_Bridge::run( 'cf', array( 'purge' ) );
	}

	/**
	 * Scan the database for bloat (no deletion).
	 *
	 * @param array $args Optional `types`: the categories the token covers.
	 * @return array|\WP_Error
	 */
	public static function scan_database( array $args ) {
		$types = self::clean_types( $args['types'] ?? null );
		if ( is_wp_error( $types ) ) {
			return $types;
		}

		$result = Cli_Bridge::run( 'db', array( 'scan' ) );
		if ( is_wp_error( $result ) || empty( $result['ok'] ) ) {
			return $result;
		}

		// Nothing chosen, so there is nothing to authorise. Issuing a token
		// here would have to pick the categories on the caller's behalf, and
		// they used to be every category, trashed posts included (#498).
		if ( empty( $types ) ) {
			$result['confirm_note'] = __( 'This preview deletes nothing. No confirm_token was issued because no categories were chosen: call scan_database again with types (for example ["post_revisions"]), or set Auto-Cleanup Types in the Database module.', 'xspeed' );
			return $result;
		}

		/*
		 * Mint the token clean_database will demand, and state what it covers.
		 *
		 * The scan is the only place the caller can see what is about to be
		 * destroyed, so it is the only honest place to authorise the delete.
		 * The token is bound to the CATEGORIES CHOSEN and the COUNTS FOUND in
		 * them at this moment: if a count moves before the delete lands, the
		 * token no longer describes reality and clean_database refuses. That
		 * closes the window where a scan is shown to a human, something
		 * changes, and the delete removes more than was agreed to. (#184)
		 */
		$result['confirm_token'] = self::mint_confirm_token( self::clean_fingerprint( $types ), $types );
		$result['confirm_types'] = $types;
		$result['confirm_note']  = sprintf(
			/* translators: %s: comma-separated category keys. */
			__( 'This preview deletes nothing. The confirm_token lets clean_database delete these categories only: %s. It expires in 5 minutes and stops working if their counts change.', 'xspeed' ),
			implode( ', ', $types )
		);

		return $result;
	}

	/**
	 * The categories a confirm_token will cover.
	 *
	 * The caller's `types` when given, else the Database module's
	 * Auto-Cleanup Types. Either way, only keys the cleaner knows, sorted
	 * and unique, so the same choice always yields the same fingerprint.
	 *
	 * The categories used to come from settings whose value was exactly
	 * `true`. The Database module has none (a dropdown and a list), so the
	 * list was always empty and the clean that followed deleted every
	 * category (#498).
	 *
	 * @param mixed $requested The caller's `types` argument, or null.
	 * @return string[]|\WP_Error Sorted category keys; empty when nothing was chosen.
	 */
	private static function clean_types( $requested ) {
		$known = array_keys( Database_Cleaner::type_labels() );

		if ( null !== $requested ) {
			$list = is_array( $requested ) ? $requested : explode( ',', (string) $requested );
			$list = array_values( array_filter( array_map( 'trim', array_map( 'strval', $list ) ), 'strlen' ) );

			$unknown = array_diff( $list, $known );
			if ( ! empty( $unknown ) ) {
				return new \WP_Error(
					'xspeed_mcp_unknown_types',
					sprintf(
						/* translators: 1: unknown keys, 2: valid keys. */
						__( 'Unknown database cleanup categories: %1$s. Valid categories: %2$s.', 'xspeed' ),
						implode( ', ', $unknown ),
						implode( ', ', $known )
					),
					array( 'status' => 400 )
				);
			}
		} else {
			$settings = Settings_Manager::get( 'database' );
			$list     = isset( $settings['included_types'] ) && is_array( $settings['included_types'] ) ? $settings['included_types'] : array();
			$list     = array_intersect( array_map( 'strval', $list ), $known );
		}

		$list = array_values( array_unique( $list ) );
		sort( $list );
		return $list;
	}

	/**
	 * The categories a token covers, with what a scan finds in each of them.
	 *
	 * Counts cover only those categories, so a change in one the caller did
	 * not choose (expired transients come and go on their own) does not make
	 * the token stale.
	 *
	 * @param string[] $types Sorted category keys.
	 */
	private static function clean_scope( array $types ): array {
		$counts = array();
		foreach ( Database_Cleaner::scan() as $key => $row ) {
			if ( in_array( $key, $types, true ) ) {
				$counts[ $key ] = is_array( $row ) ? (int) ( $row['count'] ?? 0 ) : (int) $row;
			}
		}
		ksort( $counts );

		return array(
			'enabled' => $types,
			'counts'  => $counts,
		);
	}

	/**
	 * Actions that permanently destroy content and therefore require a
	 * confirm_token, keyed by canonical command name.
	 *
	 * Keyed by ACTION, not by tool name, because the same action is
	 * reachable through several tools (the typed clean_database, the
	 * run_command gateway, and any future wrapper).
	 *
	 * @return array<string, string[]>
	 */
	private static function destructive_actions(): array {
		/**
		 * Filter the command actions that require an explicit confirmation.
		 *
		 * @since 1.1.6
		 * @param array<string, string[]> $actions Action names keyed by command.
		 */
		$declared = self::declared_at( Cli_Bridge::commands(), 'destructive' );
		$filtered = (array) apply_filters(
			'xspeed_mcp_destructive_actions',
			self::merge_action_maps( array( 'xspeed db' => array( 'clean' ) ), $declared )
		);

		// A command's own declaration is a floor: the filter can add to the
		// set, not drop an action its module calls destructive.
		return self::merge_action_maps( $filtered, $declared );
	}

	/**
	 * Typed tools that exist only while the command they wrap is registered,
	 * mapped to that command. See catalog().
	 */
	private const CONDITIONAL_TOOL_COMMANDS = array(
		'generate_critical_css' => 'xspeed ccss',
		'purge_cloudflare'      => 'xspeed cf',
		'cloudflare_verify'     => 'xspeed cf',
		'flush_object_cache'    => 'xspeed objcache',
		'test_object_cache'     => 'xspeed objcache',
		'start_preloader'       => 'xspeed preloader',
		'scan_database'         => 'xspeed db',
		'clean_database'        => 'xspeed db',
		'purge_url'             => 'xspeed cache',
		'get_cache_inventory'   => 'xspeed cache',
		'get_purge_log'         => 'xspeed cache',
		'recheck_rewrite_rules' => 'xspeed cache',
		'set_cloudflare_dev_mode' => 'xspeed cf',
		'optimize_database'     => 'xspeed db',
		'get_object_cache_status' => 'xspeed objcache',
		'toggle_object_cache'   => 'xspeed objcache',
		'manage_critical_css'   => 'xspeed ccss',
		'get_preloader_status'  => 'xspeed preloader',
		'stop_preloader'        => 'xspeed preloader',
	);

	/**
	 * Typed tools that are always in the catalog, mapped to the command they
	 * cover. See catalog().
	 */
	private const ALWAYS_TOOL_COMMANDS = array(
		'get_settings'      => 'xspeed settings',
		'update_settings'   => 'xspeed settings',
		'run_pagespeed'     => 'xspeed psi',
		'get_health'        => 'xspeed health',
		'get_score_history' => 'xspeed score',
		'purge_cache'       => 'xspeed purge',
	);

	/**
	 * The command actions each typed tool runs: tool => command => actions,
	 * `*` for every action of the command, '' for a call with no action.
	 *
	 * The two maps above say which command a typed tool belongs to; this
	 * says which of its ACTIONS the tool reaches. A command used to be
	 * skipped by the generator as soon as any typed tool named it, so every
	 * action no typed tool runs (`objcache get`, `cache edge`, `preloader
	 * set`…) had no tool at all and only run_command reached it. A proxy
	 * that refuses run_command, as the Hub does, could not reach them.
	 * catalog() now generates a tool for what is left, and that is only as
	 * exact as this list, so it is written out rather than read from names.
	 * McpToolParityTest holds it to the handlers and to every command.
	 */
	private const TYPED_TOOL_ACTIONS = array(
		'get_cache_status'        => array( 'xspeed cache' => array( '', 'status' ) ),
		'get_cache_inventory'     => array( 'xspeed cache' => array( 'inventory', 'size' ) ),
		'get_purge_log'           => array( 'xspeed cache' => array( 'purge-log' ) ),
		'purge_url'               => array( 'xspeed cache' => array( 'purge-url' ) ),
		'recheck_rewrite_rules'   => array( 'xspeed cache' => array( 'recheck-rewrite' ) ),
		'purge_cache'             => array(
			'xspeed purge' => array( '*' ),
			'xspeed cache' => array( 'purge' ),
		),
		'list_modules'            => array( 'xspeed settings' => array( '', 'list' ) ),
		'get_settings'            => array( 'xspeed settings' => array( 'get' ) ),
		'update_settings'         => array( 'xspeed settings' => array( 'update' ) ),
		'get_health'              => array( 'xspeed health' => array( '*' ) ),
		'run_pagespeed'           => array( 'xspeed psi' => array( '*' ) ),
		// run_pagespeed falls back to `score run` too; run_score is the tool
		// that owns it, since it is the one that exists on every install.
		'run_score'               => array( 'xspeed score' => array( 'run' ) ),
		'get_score_history'       => array( 'xspeed score' => array( 'history' ) ),
		'purge_cloudflare'        => array( 'xspeed cf' => array( 'purge' ) ),
		'cloudflare_verify'       => array( 'xspeed cf' => array( 'verify' ) ),
		'set_cloudflare_dev_mode' => array( 'xspeed cf' => array( 'dev-on', 'dev-off' ) ),
		'scan_database'           => array( 'xspeed db' => array( 'scan' ) ),
		'clean_database'          => array( 'xspeed db' => array( 'clean' ) ),
		'optimize_database'       => array( 'xspeed db' => array( 'optimize' ) ),
		'flush_object_cache'      => array( 'xspeed objcache' => array( 'flush' ) ),
		'test_object_cache'       => array( 'xspeed objcache' => array( 'test' ) ),
		'get_object_cache_status' => array( 'xspeed objcache' => array( '', 'status', 'snippet' ) ),
		'toggle_object_cache'     => array( 'xspeed objcache' => array( 'enable', 'disable' ) ),
		'start_preloader'         => array( 'xspeed preloader' => array( 'start' ) ),
		'get_preloader_status'    => array( 'xspeed preloader' => array( 'status' ) ),
		'stop_preloader'          => array( 'xspeed preloader' => array( 'stop' ) ),
		'generate_critical_css'   => array( 'xspeed ccss' => array( 'generate' ) ),
		'manage_critical_css'     => array( 'xspeed ccss' => array( 'list', 'clear' ) ),
	);

	/**
	 * The risk levels a CLI command declares, least to most severe.
	 *
	 * - read: inspects only.
	 * - write: changes state that can be changed back.
	 * - destructive: can't be undone, or overwrites settings; an MCP call
	 *   waits for the site owner's approval (Mcp_Approvals), or a
	 *   confirm_token where approval is switched off.
	 * - owner: never from an MCP call (credentials, consent).
	 */
	public const RISK_LEVELS = array( 'read', 'write', 'destructive', 'owner' );

	/**
	 * Validate a command's `risk` declaration.
	 *
	 * A level outside RISK_LEVELS reads as destructive, so a typo asks for a
	 * confirmation instead of opening a door.
	 *
	 * @param mixed $risk A level, a map of action => level, or null.
	 * @return string|array<string,string>|null Null when nothing is declared.
	 */
	private static function normalize_risk( $risk ) {
		$level = static function ( $value ): string {
			$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
			return in_array( $value, self::RISK_LEVELS, true ) ? $value : 'destructive';
		};
		if ( is_string( $risk ) ) {
			return $level( $risk );
		}
		if ( ! is_array( $risk ) || empty( $risk ) ) {
			return null;
		}
		$out = array();
		foreach ( $risk as $action => $value ) {
			$out[ strtolower( trim( (string) $action ) ) ] = $level( $value );
		}
		return $out;
	}

	/**
	 * The command actions declared at one risk level, in the shape the
	 * destructive and blocked maps use: command => actions, `*` for a whole
	 * command declared at that level.
	 *
	 * A map's '' entry (the call with no action) is left out: every default
	 * is a read today, and `*` would wrongly cover the named actions too.
	 *
	 * @param array<string,array<string,mixed>> $commands Cli_Bridge::commands().
	 * @param string                            $level    One of RISK_LEVELS.
	 * @return array<string,string[]>
	 */
	private static function declared_at( array $commands, string $level ): array {
		$out = array();
		foreach ( $commands as $command => $spec ) {
			$risk = self::normalize_risk( $spec['risk'] ?? null );
			if ( $level === $risk ) {
				$out[ (string) $command ] = array( '*' );
			} elseif ( is_array( $risk ) ) {
				$actions = array_keys(
					array_filter(
						$risk,
						static function ( $l, $a ) use ( $level ) {
							return $level === $l && '' !== (string) $a;
						},
						ARRAY_FILTER_USE_BOTH
					)
				);
				if ( ! empty( $actions ) ) {
					$out[ (string) $command ] = array_map( 'strval', $actions );
				}
			}
		}
		return $out;
	}

	/**
	 * Union two command => actions maps.
	 *
	 * @param array<string,string[]> $a First map.
	 * @param array<string,string[]> $b Second map.
	 * @return array<string,string[]>
	 */
	private static function merge_action_maps( array $a, array $b ): array {
		foreach ( $b as $command => $actions ) {
			$a[ $command ] = array_values( array_unique( array_merge( $a[ $command ] ?? array(), (array) $actions ) ) );
		}
		return $a;
	}

	/**
	 * Command actions an MCP call may never run, keyed by canonical command
	 * name. `*` covers every action of the command, including a call with no
	 * action at all.
	 *
	 * These are the site owner's decisions, not the assistant's: the
	 * credentials an AI client connects with, and consent to send data off
	 * the site. Turning usage analytics OFF stays allowed; only the opt-in is
	 * blocked.
	 *
	 * @return array<string, string[]>
	 */
	private static function blocked_actions(): array {
		$blocked = array(
			'xspeed mcp connect'    => array( '*' ),
			'xspeed mcp rotate'     => array( '*' ),
			'xspeed mcp disconnect' => array( '*' ),
			'xspeed privacy'        => array( 'enable' ),
		);
		$blocked = self::merge_action_maps( $blocked, self::declared_at( Cli_Bridge::commands(), 'owner' ) );

		/**
		 * Add command actions that an MCP call may never run.
		 *
		 * Receives an EMPTY map and may only add: an entry can't lift one of
		 * the defaults above. Keys are full command names ("xspeed foo"),
		 * values are action names or `*` for the whole command.
		 *
		 * @param array<string, string[]> $actions Extra blocked actions.
		 */
		$extra = apply_filters( 'xspeed_mcp_blocked_actions', array() );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $command => $actions ) {
				if ( ! is_string( $command ) || ! is_array( $actions ) ) {
					continue;
				}
				$actions = array_values( array_filter( array_map( 'strval', $actions ), 'strlen' ) );
				$actions = array_map( 'strtolower', $actions );
				$blocked[ $command ] = array_values( array_unique( array_merge( $blocked[ $command ] ?? array(), $actions ) ) );
			}
		}

		return $blocked;
	}

	/**
	 * The command a call would run when that command takes a credential and
	 * so needs the `configure` grant, or '' when it does not.
	 *
	 * Resolves the call the way blocked_action() does: run_command through
	 * Cli_Bridge::classify(), a generated tool back to its command.
	 *
	 * @param string $name Tool name.
	 * @param array  $args Decoded tool arguments.
	 * @return string Canonical command name, or ''.
	 */
	private static function configure_command( string $name, array $args ): string {
		$commands = Cli_Bridge::commands();
		$needs    = static function ( string $command ) use ( $commands ): bool {
			return ! empty( $commands[ $command ]['configure'] );
		};

		if ( 'run_command' === $name ) {
			$command = isset( $args['command'] ) ? (string) $args['command'] : '';
			if ( '' === trim( $command ) ) {
				return '';
			}
			$positional = isset( $args['args'] ) && is_array( $args['args'] ) ? $args['args'] : array();
			$resolved   = Cli_Bridge::classify( $command, $positional );
			if ( $needs( $resolved['name'] ) ) {
				return $resolved['name'];
			}
			$joined = trim( $resolved['name'] . ' ' . $resolved['action'] );
			return $needs( $joined ) ? $joined : '';
		}

		foreach ( self::cli_commands_by_tool_name()[ $name ] ?? array( str_replace( '_', ' ', $name ) ) as $command ) {
			if ( $needs( (string) $command ) ) {
				return (string) $command;
			}
		}

		return '';
	}

	/**
	 * Whether a command is blocked outright, for every action.
	 *
	 * @param string $command Canonical command name.
	 */
	private static function command_fully_blocked( string $command ): bool {
		return in_array( '*', self::blocked_actions()[ $command ] ?? array(), true );
	}

	/**
	 * Name the blocked action a call would run, or '' when it may run.
	 *
	 * Resolves every door the same way destructive_action() does: run_command
	 * through Cli_Bridge::classify(), a generated tool back to its command.
	 * An action the call does not name still matches a `*` entry, so a
	 * command with no action argument can't slip past.
	 *
	 * @param string $name Tool name.
	 * @param array  $args Decoded tool arguments.
	 * @return string Canonical "<command> <action>", or ''.
	 */
	private static function blocked_action( string $name, array $args ): string {
		if ( 'run_command' === $name ) {
			$command = isset( $args['command'] ) ? (string) $args['command'] : '';
			if ( '' === trim( $command ) ) {
				return '';
			}
			$positional = isset( $args['args'] ) && is_array( $args['args'] ) ? $args['args'] : array();
			$resolved   = Cli_Bridge::classify( $command, $positional );
			$hit        = self::blocked_hit( $resolved['name'], $resolved['action'] );
			if ( '' === $hit && '' !== $resolved['action'] ) {
				// With no registry, classify() splits "mcp rotate" into
				// "xspeed mcp" + "rotate". A three-word command name is
				// still blocked when read that way.
				$hit = self::blocked_hit( $resolved['name'] . ' ' . $resolved['action'], '' );
			}
			return $hit;
		}

		$candidates = self::cli_commands_by_tool_name()[ $name ] ?? array();
		if ( empty( $candidates ) ) {
			// Same fail-closed fallback as destructive_action(): an
			// unresolvable registry must not answer "allowed".
			$candidates = array( str_replace( '_', ' ', $name ) );
		}

		$action = isset( $args['action'] ) && is_scalar( $args['action'] )
			? strtolower( trim( (string) $args['action'] ) )
			: '';

		foreach ( $candidates as $command ) {
			$hit = self::blocked_hit( $command, $action );
			if ( '' !== $hit ) {
				return $hit;
			}
		}

		return '';
	}

	/**
	 * Match one resolved (command, action) pair against blocked_actions().
	 *
	 * @param string $command Canonical command name.
	 * @param string $action  Lower-cased action, or ''.
	 * @return string Canonical "<command> <action>", or ''.
	 */
	private static function blocked_hit( string $command, string $action ): string {
		$actions = self::blocked_actions()[ $command ] ?? null;
		if ( null === $actions ) {
			return '';
		}
		if ( in_array( '*', $actions, true ) ) {
			return trim( $command . ' ' . $action );
		}
		if ( '' !== $action && in_array( $action, $actions, true ) ) {
			return $command . ' ' . $action;
		}
		return '';
	}

	/**
	 * Name the destructive action a call would run, or an empty array if it
	 * is harmless.
	 *
	 * @param string $name Tool name.
	 * @param array  $args Decoded tool arguments.
	 * @return array{name?:string,action?:string} The classified pair, or array() when not destructive.
	 */
	private static function destructive_action( string $name, array $args ): array {
		// The gateway carries the real command in its arguments; a typed tool
		// is identified by the command it is mapped to.
		if ( 'run_command' === $name ) {
			$command = isset( $args['command'] ) ? (string) $args['command'] : '';
			if ( '' === $command ) {
				return array();
			}
			$positional = isset( $args['args'] ) && is_array( $args['args'] ) ? $args['args'] : array();
			return self::destructive_resolved( Cli_Bridge::classify( $command, $positional ) );
		}

		if ( 'clean_database' === $name ) {
			return self::destructive_hit( Cli_Bridge::classify( 'db', array( 'clean' ) ) );
		}

		/*
		 * The third door: the tool generated for every registered CLI command.
		 *
		 * run_command and clean_database were the two names this guard knew,
		 * so a command whose destructive action the filter names was still
		 * reachable without a confirm_token by calling its own generated tool
		 * — `xspeed_cfe` with action `remove` ran what
		 * run_command("cfe", ["remove"]) would have refused. The generated
		 * tool takes its action as the `action` property, so resolve the name
		 * back to a command and classify that action exactly as the gateway
		 * classifies its own.
		 */
		// An absent action is still classified: a command registered with
		// `*` is destructive whatever it is called with, and many commands
		// take no action argument at all.
		$action = isset( $args['action'] ) ? (string) $args['action'] : '';

		$candidates = self::cli_commands_by_tool_name()[ $name ] ?? array();
		if ( empty( $candidates ) ) {
			/*
			 * The map has no entry for this tool name. Two ways to get here
			 * and neither may answer "harmless":
			 *
			 *   - the registry is unavailable (an unbooted module, a call
			 *     arriving before modules register, a bare unit-test context);
			 *   - the registry is POPULATED but does not contain the command
			 *     this tool name came from — Cli_Bridge::commands() memoises
			 *     in a function-local static with no reset, so a module that
			 *     registers its commands after the first call is invisible to
			 *     the map while its generated tool is still dispatchable.
			 *
			 * This condition used to also require `array() === commands()`,
			 * which made the second case fall through with no candidates at
			 * all and return "not destructive" — the gate opening precisely
			 * where it was least able to see. Fall back on the naive inverse
			 * of cli_tool_name() in both cases. It is the mapping that can be
			 * wrong (underscores in a command name), but wrong here means
			 * asking for a confirm_token that was not strictly needed, never
			 * skipping one that was.
			 */
			$candidates = array( str_replace( '_', ' ', $name ) );
		}

		foreach ( $candidates as $command ) {
			$hit = self::destructive_resolved( Cli_Bridge::classify( $command, array( $action ) ) );
			if ( ! empty( $hit ) ) {
				return $hit;
			}
		}

		return array();
	}

	/**
	 * destructive_hit(), plus the reading an unresolved registry needs.
	 *
	 * With no registry, classify() splits "widget import" into "xspeed
	 * widget" + "import". A three-word command registered with `*` must
	 * still be found, so the joined name is tried when the split misses.
	 *
	 * @param array{name:string,action:string} $resolved Output of Cli_Bridge::classify().
	 * @return array{name?:string,action?:string}
	 */
	private static function destructive_resolved( array $resolved ): array {
		$hit = self::destructive_hit( $resolved );
		if ( empty( $hit ) && '' !== $resolved['name'] && '' !== $resolved['action'] ) {
			$hit = self::destructive_hit(
				array(
					'name'   => $resolved['name'] . ' ' . $resolved['action'],
					'action' => '',
				)
			);
		}
		return $hit;
	}

	/**
	 * Whether the command behind a call says the call's grant approves it.
	 *
	 * The command gets the same positional args and options it would be run
	 * with, so the grant is checked against the target that would be
	 * changed. Anything unclear (no declaration, an unresolved command, a
	 * callback that throws) answers false, which keeps the approval or the
	 * scope check.
	 *
	 * @param array{name?:string,action?:string} $call Command, and the action it must run when set.
	 * @param string                             $name Tool name.
	 * @param array                              $args Decoded tool arguments.
	 */
	private static function grant_approves( array $call, string $name, array $args ): bool {
		$command = (string) ( $call['name'] ?? '' );
		$spec    = Cli_Bridge::commands()[ $command ] ?? null;
		if ( ! is_array( $spec ) || empty( $spec['grant_approves'] ) || ! is_callable( $spec['grant_approves'] ) ) {
			return false;
		}

		$resolved = self::command_call( $command, $spec, $name, $args );
		if ( null === $resolved ) {
			return false;
		}
		list( $action, $rest, $options ) = $resolved;
		if ( array_key_exists( 'action', $call ) && $action !== (string) $call['action'] ) {
			return false;
		}

		try {
			return true === call_user_func( $spec['grant_approves'], $action, $rest, $options );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * The commands a call reaches: the run_command target, or every command
	 * a generated tool name could have come from.
	 *
	 * @param string $name Tool name.
	 * @param array  $args Decoded tool arguments.
	 * @return string[]
	 */
	private static function commands_for_call( string $name, array $args ): array {
		if ( 'run_command' === $name ) {
			$split = Cli_Bridge::split(
				isset( $args['command'] ) ? (string) $args['command'] : '',
				isset( $args['args'] ) && is_array( $args['args'] ) ? $args['args'] : array()
			);
			return '' === $split['name'] ? array() : array( $split['name'] );
		}
		return self::cli_commands_by_tool_name()[ $name ] ?? array();
	}

	/**
	 * The refusal Cli_Bridge::run() would give a flag in this call, or null.
	 *
	 * @param string $name Tool name.
	 * @param array  $args Decoded tool arguments.
	 */
	private static function invalid_flags( string $name, array $args ): ?\WP_Error {
		foreach ( self::commands_for_call( $name, $args ) as $command ) {
			$spec     = Cli_Bridge::commands()[ $command ] ?? null;
			$resolved = is_array( $spec ) ? self::command_call( $command, $spec, $name, $args ) : null;
			if ( null === $resolved ) {
				continue;
			}
			$flags = Cli_Bridge::normalize_flags( (array) ( $spec['synopsis'] ?? array() ), $resolved[2] );
			if ( $flags instanceof \WP_Error ) {
				return $flags;
			}
		}
		return null;
	}

	/**
	 * Capabilities a call needs from the person it acts for, from each
	 * reached command's `capabilities` declaration. A declaration that
	 * throws asks for a network administrator, the fail-closed answer.
	 *
	 * @param string $name Tool name.
	 * @param array  $args Decoded tool arguments.
	 * @return string[]
	 */
	private static function required_capabilities( string $name, array $args ): array {
		$caps = array();
		foreach ( self::commands_for_call( $name, $args ) as $command ) {
			$spec = Cli_Bridge::commands()[ $command ] ?? null;
			if ( ! is_array( $spec ) || empty( $spec['capabilities'] ) || ! is_callable( $spec['capabilities'] ) ) {
				continue;
			}
			$resolved = self::command_call( $command, $spec, $name, $args );
			if ( null === $resolved ) {
				continue;
			}
			try {
				$more = call_user_func( $spec['capabilities'], $resolved[0], $resolved[1], $resolved[2] );
			} catch ( \Throwable $e ) {
				$more = array( 'manage_network_plugins' );
			}
			$caps = array_merge( $caps, array_map( 'strval', is_array( $more ) ? $more : array() ) );
		}
		return array_values( array_unique( $caps ) );
	}

	/**
	 * Whether a call sends a --grant, the way the command reads it, that the
	 * command's own `grant_approves` check accepts.
	 *
	 * @param string $name Tool name.
	 * @param array  $args Decoded tool arguments.
	 */
	private static function carries_grant( string $name, array $args ): bool {
		foreach ( self::commands_for_call( $name, $args ) as $command ) {
			$spec     = Cli_Bridge::commands()[ $command ] ?? null;
			$resolved = is_array( $spec ) ? self::command_call( $command, $spec, $name, $args ) : null;
			// Counted only when the command's own grant check accepts it,
			// not for any value in `grant`. (#1081)
			if ( null !== $resolved && is_string( $resolved[2]['grant'] ?? null ) && '' !== $resolved[2]['grant'] && is_callable( $spec['grant_approves'] ?? null ) ) {
				try {
					if ( true === call_user_func( $spec['grant_approves'], $resolved[0], $resolved[1], $resolved[2] ) ) {
						return true;
					}
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
		}
		return false;
	}

	/**
	 * The action, remaining positionals and options a call hands a command,
	 * the way it would be run. Null when a run_command call names another
	 * command.
	 *
	 * @param string $command Command name.
	 * @param array  $spec    Its cli_commands() entry.
	 * @param string $name    Tool name.
	 * @param array  $args    Decoded tool arguments.
	 * @return array{0:string,1:array<int,string>,2:array<string,mixed>}|null
	 */
	private static function command_call( string $command, array $spec, string $name, array $args ): ?array {
		if ( 'run_command' === $name ) {
			$split = Cli_Bridge::split(
				isset( $args['command'] ) ? (string) $args['command'] : '',
				isset( $args['args'] ) && is_array( $args['args'] ) ? $args['args'] : array()
			);
			if ( $split['name'] !== $command ) {
				return null;
			}
			$positional = $split['args'];
			$options    = isset( $args['options'] ) && is_array( $args['options'] ) ? $args['options'] : array();
		} else {
			// Same mapping cli_handler_for() applies: synopsis positionals in
			// order, stopping at the first gap; everything else is an option.
			$positional = array();
			$options    = self::cli_options_from_tool( $args, self::cli_option_renames( (array) ( $spec['synopsis'] ?? array() ) ) );
			$gap        = false;
			foreach ( (array) ( $spec['synopsis'] ?? array() ) as $arg ) {
				if ( ! isset( $arg['name'] ) || ( isset( $arg['type'] ) && 'positional' !== $arg['type'] ) ) {
					continue;
				}
				$pname   = (string) $arg['name'];
				$present = array_key_exists( $pname, $options ) && '' !== (string) $options[ $pname ];
				if ( ! $present ) {
					$gap = true;
				} elseif ( ! $gap ) {
					$positional[] = (string) $options[ $pname ];
				}
				unset( $options[ $pname ] );
			}
		}
		unset( $options['approval_id'], $options['confirm_token'] );

		// The flags as the command will get them, so a capability check that
		// reads `! empty( $options['site'] )` sees what runs. An invalid value
		// stays as sent: dispatch() refuses it through invalid_flags().
		$flags = Cli_Bridge::normalize_flags( (array) ( $spec['synopsis'] ?? array() ), $options );
		if ( is_array( $flags ) ) {
			$options = $flags;
		}

		$action = strtolower( trim( (string) ( $positional[0] ?? '' ) ) );
		return array( $action, array_values( array_slice( $positional, 1 ) ), $options );
	}

	/**
	 * Render a classified pair as the canonical "<command> <action>".
	 *
	 * @param array{name?:string,action?:string} $action Pair from destructive_action().
	 * @return string Canonical name, or '' for the empty (harmless) pair.
	 */
	private static function canonical_action( array $action ): string {
		if ( empty( $action['name'] ) ) {
			return '';
		}
		return trim( $action['name'] . ' ' . ( $action['action'] ?? '' ) );
	}

	/**
	 * Is a classified (command, action) pair one the filter calls destructive?
	 *
	 * @param array{name:string,action:string} $resolved Output of Cli_Bridge::classify().
	 * @return array{name?:string,action?:string} The pair, or array() when not destructive.
	 */
	private static function destructive_hit( array $resolved ): array {
		if ( '' === $resolved['name'] ) {
			return array();
		}

		$destructive = self::destructive_actions();
		if ( ! isset( $destructive[ $resolved['name'] ] ) ) {
			return array();
		}
		$actions = (array) $destructive[ $resolved['name'] ];
		if ( ! in_array( '*', $actions, true ) && ! in_array( $resolved['action'], $actions, true ) ) {
			return array();
		}

		return array(
			'name'   => $resolved['name'],
			'action' => $resolved['action'],
		);
	}

	/**
	 * Which CLI command(s) a generated tool name could have come from.
	 *
	 * cli_tool_name() replaces spaces with underscores, which is not
	 * injective: a command named "xspeed foo bar" and one named
	 * "xspeed foo_bar" produce the same tool name, and splitting the tool
	 * name back on underscores cannot tell them apart. So the map is built
	 * forwards — cli_tool_name() applied to every registered command, the
	 * same function over the same input set that named the tools in the
	 * first place. No Free command carries an underscore today; a Pro or
	 * third-party module registering one must not quietly disarm this guard.
	 *
	 * A tool name claimed by two commands keeps both, and the caller treats
	 * the call as destructive if any of them is — the fail-closed direction,
	 * the same reasoning Cli_Bridge::classify() applies when the registry
	 * cannot resolve an input at all.
	 *
	 * @return array<string,string[]> Tool name => the commands that produce it.
	 */
	private static function cli_commands_by_tool_name(): array {
		$map = array();
		foreach ( array_keys( Cli_Bridge::commands() ) as $command ) {
			$tool_name = self::cli_tool_name( (string) $command );
			if ( '' === $tool_name ) {
				continue;
			}
			$map[ $tool_name ][] = (string) $command;
		}
		return $map;
	}

	/**
	 * Marker: this build gates destructive command actions on a confirm_token
	 * whichever tool they are reached through, generated tools included.
	 *
	 * Add-ons that register a destructive CLI action need to know whether the
	 * host plugin will demand the second factor for them. Where this method
	 * is absent they have to refuse the action themselves when it arrives
	 * from anywhere but the dashboard or real wp-cli; where it answers true
	 * they can let the confirmation gate do the work. Keep it — an add-on
	 * keys its refusal on the absence, so removing it is a behaviour change
	 * in another plugin.
	 */
	public static function supports_command_confirmation(): bool {
		return true;
	}

	/**
	 * The one destructive action whose token comes from a preview tool.
	 *
	 * `scan_database` is the only surface that shows what a delete would
	 * remove, so its token is sealed to that preview and nothing else may
	 * mint one — including `xspeed_db` with `action: clean`, which is just
	 * another door onto the same rows.
	 */
	private const PREVIEW_CONFIRMED_ACTION = 'xspeed db clean';

	/**
	 * The site owner's approval for a destructive action.
	 *
	 * A call without approval_id files a request and is refused with the id
	 * and where the owner decides. The id travels in the MESSAGE, because
	 * Mcp_Server::call_tool() renders a WP_Error as its message alone.
	 *
	 * @param array         $args    Decoded tool arguments.
	 * @param string        $tool    Tool name the call arrived on.
	 * @param array         $action  Classified pair from destructive_action().
	 * @param bool          $consume Claim the approval (the last check before running).
	 * @param string[]|null $types   Categories from the token already consumed by invoke().
	 * @param string[]      $caps    Capabilities the approver must hold on multisite.
	 * @return true|\WP_Error
	 */
	private static function verify_approval( array $args, string $tool, array $action, bool $consume, ?array $types = null, array $caps = array() ) {
		if ( self::PREVIEW_CONFIRMED_ACTION === self::canonical_action( $action ) ) {
			// The owner approves deletion categories, not the bytes of a renewable token.
			if ( null === $types ) {
				$types = self::verify_confirm_token( $args, $tool, $action, false );
				if ( is_wp_error( $types ) ) {
					return $types;
				}
			}
			if ( 'run_command' === $tool ) {
				$args['options']['types'] = $types;
			} else {
				$args['types'] = $types;
			}
		}

		// Checked exactly as sent: an id with padding or in capitals is
		// refused, not trimmed and lower-cased into a real one (#958 QA
		// round 6). A non-string id is refused too, not asked again.
		$id = $args['approval_id'] ?? null;
		if ( null !== $id && '' !== $id ) {
			return Mcp_Approvals::check( is_string( $id ) ? $id : '', $tool, $args, $consume );
		}

		// The action is shown to the owner and sent back to the caller, and a
		// run_command line can carry an inline --key in it (Miu, #975 round 3).
		$canonical = Mcp_Activity_Log::redact_text( self::canonical_action( $action ) );
		$request   = Mcp_Approvals::request( $tool, $canonical, $args, self::$channel, $caps );
		if ( is_wp_error( $request ) ) {
			return $request;
		}

		return new \WP_Error(
			'xspeed_mcp_approval_required',
			sprintf(
				/* translators: 1: the action, such as "xspeed migrate apply". 2: wp-admin URL. 3: approval id. 4: minutes until it expires. */
				__( '"%1$s" can\'t be undone, so the site owner has to approve it first. Ask them to approve or deny it in wp-admin: %2$s. After they approve, repeat this exact call with approval_id: %3$s. The request expires in %4$d minutes.', 'xspeed' ),
				$canonical,
				admin_url( 'admin.php?page=xspeed' ),
				$request['id'],
				(int) ceil( ( $request['expires'] - time() ) / MINUTE_IN_SECONDS )
			),
			array(
				'status'      => 403,
				'action'      => $canonical,
				'approval_id' => $request['id'],
			)
		);
	}

	/**
	 * Verify (and consume) the confirm_token for a destructive action.
	 *
	 * @param array  $args   Decoded tool arguments.
	 * @param string $tool   Tool name the call arrived on.
	 * @param array  $action Classified pair from destructive_action().
	 * @param bool   $consume Claim the token only after the owner has approved.
	 * @return true|string[]|\WP_Error The database clean's categories, true for any other action.
	 */
	private static function verify_confirm_token( array $args, string $tool, array $action, bool $consume = true ) {
		$token = isset( $args['confirm_token'] ) ? (string) $args['confirm_token'] : '';
		if ( '' === $token ) {
			return self::confirm_required( $tool, $action );
		}

		$is_clean = self::PREVIEW_CONFIRMED_ACTION === self::canonical_action( $action );

		// Inspect the preview while waiting for its owner; the execution path
		// still requires the atomic single-use claim.
		$sealed = $consume ? self::consume_confirm_token( $token ) : self::read_confirm_token( $token );
		if ( null === $sealed ) {
			return new \WP_Error(
				'xspeed_mcp_confirm_invalid',
				__( 'That confirm_token is unknown or has expired (they last 5 minutes). Ask for a fresh one by making the same call without a confirm_token.', 'xspeed' ),
				array( 'status' => 400 )
			);
		}

		// Computed only now: for the database clean the fingerprint is a scan
		// of the token's categories, and a call refused for having no token
		// at all should not pay for one. A clean token minted before tokens
		// carried their categories has none to hold the delete to, so it
		// never matches and is treated as stale.
		$types    = $sealed['types'];
		$expected = $is_clean
			? ( empty( $types ) ? '' : self::clean_fingerprint( $types ) )
			: self::confirm_fingerprint( $action );

		if ( '' === $expected || ! hash_equals( $sealed['fingerprint'], $expected ) ) {
			return new \WP_Error(
				'xspeed_mcp_confirm_stale',
				$is_clean
					? __( 'The database changed since that scan, so the preview no longer describes what would be deleted. Run scan_database again and confirm against the new result.', 'xspeed' )
					: __( 'That confirm_token was issued for a different action, so it does not authorise this one. Repeat this exact call without a confirm_token to get one that does.', 'xspeed' ),
				array( 'status' => 409 )
			);
		}

		if ( ! $is_clean ) {
			return true;
		}

		/*
		 * The categories travel as the caller's own `types` option through
		 * run_command, and as the `types` argument of the generated xspeed_db
		 * tool. Either way the CLI cleans every category when it is left out,
		 * so it must name exactly what the token covers. clean_database takes
		 * them from the token itself.
		 */
		if ( 'clean_database' !== $tool ) {
			if ( 'run_command' === $tool ) {
				$given = isset( $args['options'] ) && is_array( $args['options'] ) ? ( $args['options']['types'] ?? '' ) : '';
			} else {
				$given = $args['types'] ?? '';
			}
			$asked = self::clean_types( $given );
			if ( is_wp_error( $asked ) || $asked !== $types ) {
				return new \WP_Error(
					'xspeed_mcp_confirm_categories',
					sprintf(
						/* translators: %s: comma-separated category keys. */
						__( 'That confirm_token covers these categories only: %s. Pass exactly those as the "types" option, or use clean_database.', 'xspeed' ),
						implode( ',', $types )
					),
					array( 'status' => 409 )
				);
			}
		}

		return $types;
	}

	/**
	 * Refuse a destructive call that arrived without a confirm_token.
	 *
	 * Two shapes, because the two kinds of destructive action differ in where
	 * a token can honestly come from.
	 *
	 * `xspeed db clean` has a preview — `scan_database` — and the token is
	 * sealed to what that preview showed. Refuse and point at it; minting one
	 * here would authorise a delete nobody had been shown.
	 *
	 * Every other destructive action has no preview, and until now borrowed
	 * the database scope: the caller was told to "call scan_database first"
	 * for a token sealed to a fingerprint of row counts, which
	 * verify_confirm_token() would then reject as not matching. On an install
	 * where `xspeed db` is not registered there was no minting path at all,
	 * so the gate could not be passed by any sequence of calls. A guard that
	 * cannot be satisfied is a broken feature, and the pressure it creates is
	 * to delete the guard. (#184)
	 *
	 * So the refusal itself mints the token, sealed to this action. That is
	 * not authentication — the connection is already authenticated and holds
	 * write scope — it is a deliberate second round trip: the caller has to
	 * read a message naming what it is about to destroy and decide to send
	 * the call again. The token is single use, expires in five minutes, and
	 * confirms nothing but the action it names.
	 *
	 * The token travels in the MESSAGE, not just the error data:
	 * Mcp_Server::call_tool() renders a WP_Error as its message text alone
	 * and drops the data, so a token that lived only in the data would never
	 * reach the caller and the gate would stay unsatisfiable over MCP.
	 *
	 * @param string $tool   Tool name the call arrived on.
	 * @param array  $action Classified pair from destructive_action().
	 * @return \WP_Error
	 */
	private static function confirm_required( string $tool, array $action ): \WP_Error {
		$canonical = Mcp_Activity_Log::redact_text( self::canonical_action( $action ) );

		if ( self::PREVIEW_CONFIRMED_ACTION === $canonical ) {
			return new \WP_Error(
				'xspeed_mcp_confirm_required',
				__( 'This permanently deletes content and cannot be undone. Call scan_database first to see exactly what would be removed, then pass the confirm_token it returns.', 'xspeed' ),
				array(
					'status'      => 400,
					'action'      => $canonical,
					'log_message' => sprintf( 'Refused %s: no confirm_token (scan_database mints it).', $canonical ),
				)
			);
		}

		$token = self::mint_confirm_token( self::confirm_fingerprint( $action ) );

		$repeat = 'run_command' === $tool
			? sprintf(
				/* translators: %s: the confirm_token to send back. */
				__( 'Call run_command again with the same command plus confirm_token: %s', 'xspeed' ),
				$token
			)
			: ( '' === (string) ( $action['action'] ?? '' )
				? sprintf(
					/* translators: 1: tool name, 2: the confirm_token to send back. */
					__( 'Call %1$s again with the same arguments plus confirm_token: %2$s', 'xspeed' ),
					$tool,
					$token
				)
				: sprintf(
					/* translators: 1: tool name, 2: action value, 3: the confirm_token to send back. */
					__( 'Call %1$s again with action: %2$s plus confirm_token: %3$s', 'xspeed' ),
					$tool,
					// The action value can carry an inline key, like the heading (Miu, #975 round 4).
					Mcp_Activity_Log::redact_text( (string) ( $action['action'] ?? '' ) ),
					$token
				) );

		return new \WP_Error(
			'xspeed_mcp_confirm_required',
			sprintf(
				/* translators: 1: canonical "<command> <action>", 2: how to repeat the call. */
				__( '"%1$s" is destructive and cannot be undone, so it needs a second, deliberate call. %2$s — the token is single use and expires in 5 minutes.', 'xspeed' ),
				$canonical,
				$repeat
			),
			array(
				'status'        => 400,
				'action'        => $canonical,
				'confirm_token' => $token,
				'expires_in'    => self::CONFIRM_TOKEN_TTL,
				'log_message'   => sprintf( 'Refused %s: awaiting confirm_token.', $canonical ),
			)
		);
	}

	/**
	 * The activity-log text for a refusal.
	 *
	 * A refusal that mints a token puts that token in its message, because
	 * that is the only channel the caller can read it on. The activity log is
	 * a different audience and a durable one, so it takes the redacted twin
	 * the error carries alongside.
	 *
	 * @param \WP_Error $error Refusal to describe.
	 * @return string
	 */
	private static function loggable_error( \WP_Error $error ): string {
		$data = $error->get_error_data();
		if ( is_array( $data ) && ! empty( $data['log_message'] ) ) {
			return (string) $data['log_message'];
		}
		return $error->get_error_message();
	}

	/**
	 * The scope a confirm_token for this action is sealed to.
	 *
	 * `xspeed db clean` is not sealed here: its token comes from
	 * scan_database, sealed to the categories chosen and the counts found in
	 * them (clean_fingerprint()), and nothing else mints one.
	 *
	 * Every other action is sealed to itself — the (command, action) pair —
	 * because there is nothing else to bind to and binding to the database
	 * would make the token both meaningless (it proves nothing about the
	 * action) and fragile (any unrelated write invalidates it). A token for
	 * `xspeed cfe pause` therefore does not confirm `xspeed cfe remove`.
	 *
	 * @param array $action Classified pair from destructive_action().
	 * @return string
	 */
	private static function confirm_fingerprint( array $action ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					(string) ( $action['name'] ?? '' ),
					(string) ( $action['action'] ?? '' ),
				)
			)
		);
	}

	/**
	 * Fingerprint of the covered categories and their counts, so a token
	 * cannot outlive what it described.
	 *
	 * @param string[] $types Sorted category keys.
	 */
	private static function clean_fingerprint( array $types ): string {
		return hash( 'sha256', (string) wp_json_encode( self::clean_scope( $types ) ) );
	}

	/** Lifetime of a confirm_token, from mint to refusal. */
	private const CONFIRM_TOKEN_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Storage key for a minted token (the token itself is never stored).
	 *
	 * The `xspeed_mcp_clean_` prefix predates tokens for actions other than
	 * the database clean. It is the on-disk format, and purge_expired_confirm_
	 * tokens() sweeps by exactly this prefix, so renaming it would strand
	 * every token minted by the running build.
	 */
	private static function confirm_token_key( string $token ): string {
		return 'xspeed_mcp_clean_' . hash( 'sha256', $token );
	}

	/*
	 * The token is held in an OPTION, not a transient.
	 *
	 * scan_database and clean_database are two separate HTTP requests, so the
	 * token has to survive between them. With an external object cache
	 * installed, set_transient() writes to that cache ONLY and never touches
	 * the options table — so on any site whose object cache is
	 * non-persistent, flushed between requests, or simply orphaned (a stale
	 * W3TC/Redis drop-in pointing at a dead backend), the token evaporates the
	 * moment it is minted.
	 *
	 * That does not fail safe. It makes the confirmation UNSATISFIABLE:
	 * clean_database can never be authorised by any sequence of calls, and the
	 * operator's only remaining route to the feature is the admin panel. A
	 * guard that cannot be passed is a broken feature, and the pressure it
	 * creates is to remove the guard. Reproduced on a stack running W3 Total
	 * Cache's object-cache drop-in: every freshly minted token was refused as
	 * "unknown or expired" on the very next request. (#184)
	 *
	 * Options are backed by the database, so the token persists whatever the
	 * object cache does. Expiry is carried in the stored value and checked on
	 * read, since options have no TTL of their own.
	 */

	/**
	 * Mint a single-use token sealed to a scope fingerprint.
	 *
	 * @param string   $fingerprint Scope the token confirms — see confirm_fingerprint().
	 * @param string[] $types       The database clean's categories; empty for any other action.
	 * @return string
	 */
	private static function mint_confirm_token( string $fingerprint, array $types = array() ): string {
		$token = wp_generate_password( 32, false );

		// autoload=no: this is read once, by one request, minutes from now.
		add_option(
			self::confirm_token_key( $token ),
			wp_json_encode(
				array(
					'fingerprint' => $fingerprint,
					'types'       => $types,
					'expires'     => time() + self::CONFIRM_TOKEN_TTL,
				)
			),
			'',
			'no'
		);

		self::purge_expired_confirm_tokens();

		return $token;
	}

	/** Read preview intent without claiming it while the owner decides. */
	private static function read_confirm_token( string $token ): ?array {
		$stored = get_option( self::confirm_token_key( $token ) );
		return self::confirm_token_data( $stored );
	}

	/** Decode the same scope for inspection and after an atomic claim. */
	private static function confirm_token_data( $stored ): ?array {
		$data = is_string( $stored ) ? json_decode( $stored, true ) : null;
		if ( ! is_array( $data ) || empty( $data['fingerprint'] ) || ! isset( $data['expires'] ) || time() > (int) $data['expires'] ) {
			return null;
		}
		return array(
			'fingerprint' => (string) $data['fingerprint'],
			'types'       => isset( $data['types'] ) && is_array( $data['types'] ) ? array_values( array_map( 'strval', $data['types'] ) ) : array(),
		);
	}

	/**
	 * Read a minted token's sealed fingerprint and categories, or null if
	 * unknown/expired. A token minted before tokens carried categories comes
	 * back with an empty list.
	 *
	 * Consumes the record either way: a token is single use, so one approval
	 * can never authorise a second, different deletion.
	 *
	 * @return array{fingerprint:string,types:string[]}|null
	 */
	private static function consume_confirm_token( string $token ): ?array {
		global $wpdb;

		$key    = self::confirm_token_key( $token );
		$stored = get_option( $key );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}

		/*
		 * The claim is the DELETE, and nothing before it.
		 *
		 * This used to read the option, decide it existed, and then call
		 * delete_option() — check-then-act, with the whole verification
		 * sitting inside the gap. Twenty calls carrying one token, arriving
		 * together, all read the row before any of them removed it, and all
		 * twenty passed. QA measured six getting through and the database
		 * clean running six times. A persistent object cache widens it
		 * further: get_option() keeps answering from cache after the row is
		 * gone, so the read cannot be the gate under any timing.
		 *
		 * A single DELETE is the only step here MySQL makes atomic. InnoDB
		 * takes a row lock, exactly one statement reports a row affected, and
		 * every other concurrent caller sees zero however they got here. So
		 * the row's disappearance IS the permission, and the read above is
		 * demoted to what it should always have been — a way to recover the
		 * fingerprint, not evidence of anything.
		 *
		 * Raw rather than delete_option() because delete_option() reports
		 * whether it thinks a row existed, not whether THIS caller removed
		 * it, and it decides that from a cache. rows_affected comes from the
		 * server.
		 */
		// No database, no atomic claim, no confirmation. Refusing here costs a
		// caller one retry; the alternative is granting permission on the
		// strength of a read that was never proof of anything.
		if ( ! $wpdb instanceof \wpdb && ! is_object( $wpdb ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the atomic claim needs rows_affected from the server; the cache entry is dropped right after.
		$claimed = $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $key )
		);

		// Whoever won, the row is gone for everyone; a cache still holding it
		// would let a later read look live.
		wp_cache_delete( $key, 'options' );

		if ( 1 !== (int) $claimed ) {
			return null;
		}

		return self::confirm_token_data( $stored );
	}

	/**
	 * Drop token rows nobody consumed.
	 *
	 * Options have no TTL, so an unused token would otherwise sit in
	 * wp_options forever — a scan that is never followed by a clean is the
	 * normal case, not the exception.
	 */
	private static function purge_expired_confirm_tokens(): void {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no options API for "select by key prefix"; runs only when a token is minted.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'xspeed_mcp_clean_' ) . '%'
			)
		);

		foreach ( (array) $names as $name ) {
			$data = json_decode( (string) get_option( $name ), true );
			if ( ! is_array( $data ) || ! isset( $data['expires'] ) || time() > (int) $data['expires'] ) {
				delete_option( $name );
			}
		}
	}

	/**
	 * Clean database bloat (destructive).
	 *
	 * @param array $args Unused.
	 * @return array|\WP_Error
	 */
	public static function clean_database( array $args ) {
		/*
		 * The scan-before-clean confirmation is enforced in invoke(), which
		 * every tool passes through — see destructive_action(). It is NOT
		 * repeated here: the token is single-use, so checking it twice would
		 * consume it on the first check and reject the caller on the second.
		 *
		 * Reaching this line means the dispatcher already verified a token
		 * bound to a scan of the current database state. (#184)
		 *
		 * The categories come from that token, and nowhere else. Without
		 * --types the CLI cleans every category, which is how a site that
		 * had chosen only revisions lost its trashed posts (#498).
		 */
		unset( $args );
		$types                 = self::$confirmed_types;
		self::$confirmed_types = null;
		if ( empty( $types ) ) {
			return new \WP_Error(
				'xspeed_mcp_confirm_required',
				__( 'This permanently deletes content and cannot be undone. Call scan_database first to see exactly what would be removed, then pass the confirm_token it returns.', 'xspeed' ),
				array( 'status' => 400 )
			);
		}
		return Cli_Bridge::run( 'db', array( 'clean' ), array( 'types' => implode( ',', $types ) ) );
	}

	/**
	 * Flush the persistent object cache, or on multisite one site's part.
	 *
	 * @param array $args subsite?: bool. Not `site`, which the Hub keeps for itself.
	 * @return array|\WP_Error
	 */
	public static function flush_object_cache( array $args ) {
		// The command reads the site from the request it runs in, which over
		// MCP is the site whose endpoint was called: the CLI's --url.
		$assoc = array();
		if ( ! empty( $args['subsite'] ) && filter_var( $args['subsite'], FILTER_VALIDATE_BOOLEAN ) ) {
			$assoc['site'] = true;
		}
		/*
		 * Refused rather than narrowed to this site (#1057): a caller asking
		 * for the network flush wants every site cleared, and a one-site
		 * flush reported as "Flushed." would leave the others stale with no
		 * sign of it. The refusal names `subsite: true`.
		 */
		if ( empty( $assoc['site'] ) && ! Mcp_Principal::may_reach_network() ) {
			return \XSpeed\Modules\ObjectCache\ObjectCacheModule::network_flush_refusal();
		}
		return Cli_Bridge::run( 'objcache', array( 'flush' ), $assoc );
	}

	/**
	 * Start the cache preloader.
	 *
	 * @param array $args Unused.
	 * @return array|\WP_Error
	 */
	public static function start_preloader( array $args ) {
		unset( $args );
		return Cli_Bridge::run( 'preloader', array( 'start' ) );
	}

	/**
	 * Full health diagnostics (checks + stats + buckets + activity).
	 * Direct typed payload — same tier as get_cache_status — so the agent
	 * gets structured tones/ids instead of parsing CLI log lines.
	 *
	 * @param array $args Unused.
	 * @return array
	 */
	public static function get_health( array $args ) {
		unset( $args );
		return array(
			'checks'    => \XSpeed\Health::checks(),
			'stats'     => Cache::get_stats(),
			'buckets'   => \XSpeed\Hit_Counter::buckets(),
			'hit_daily' => \XSpeed\Hit_Counter::daily_series( 30 ),
			'activity'  => \XSpeed\Activity_Log::entries(),
		);
	}

	/**
	 * Stored benchmark runs + settings-change events (trend data).
	 *
	 * @param array $args { limit?:int }.
	 * @return array
	 */
	public static function get_benchmark_history( array $args ) {
		$limit   = isset( $args['limit'] ) ? max( 1, min( 100, (int) $args['limit'] ) ) : 100;
		$changes = array();
		foreach ( \XSpeed\Activity_Log::entries() as $entry ) {
			if ( 'settings_changed' === ( $entry['type'] ?? '' ) ) {
				$changes[] = array(
					'ts'      => (int) $entry['ts'],
					'message' => (string) $entry['message'],
				);
			}
		}
		return array(
			'runs'    => Cache_Benchmark::history( $limit ),
			'changes' => $changes,
		);
	}

	/**
	 * Purge a single URL's cache entries.
	 *
	 * @param array $args { url:string }.
	 * @return array|\WP_Error
	 */
	/**
	 * Inspect what is in the page cache (pages + age, or size breakdown).
	 *
	 * @param array $args detail: pages|size, limit.
	 * @return array|\WP_Error
	 */
	public static function get_cache_inventory( array $args ) {
		$detail = isset( $args['detail'] ) ? (string) $args['detail'] : 'pages';
		$action = 'size' === $detail ? 'size' : 'inventory';
		$assoc  = array();
		if ( isset( $args['limit'] ) && '' !== $args['limit'] ) {
			$assoc['limit'] = (string) $args['limit'];
		}
		return Cli_Bridge::run( 'cache', array( $action ), $assoc );
	}

	/**
	 * Recent cache purges and their causes.
	 *
	 * @param array $args limit.
	 * @return array|\WP_Error
	 */
	public static function get_purge_log( array $args ) {
		$assoc = array();
		if ( isset( $args['limit'] ) && '' !== $args['limit'] ) {
			$assoc['limit'] = (string) $args['limit'];
		}
		return Cli_Bridge::run( 'cache', array( 'purge-log' ), $assoc );
	}

	/**
	 * Re-verify (and repair) the server rewrite rules.
	 *
	 * @param array $args Unused.
	 * @return array|\WP_Error
	 */
	public static function recheck_rewrite_rules( array $args ) {
		unset( $args );
		return Cli_Bridge::run( 'cache', array( 'recheck-rewrite' ) );
	}

	/**
	 * Turn Cloudflare development mode on or off.
	 *
	 * A boolean rather than two tools: dev-on and dev-off are one decision,
	 * and offering them separately doubles the surface for no gain.
	 *
	 * @param array $args enabled (bool, required).
	 * @return array|\WP_Error
	 */
	public static function set_cloudflare_dev_mode( array $args ) {
		if ( ! array_key_exists( 'enabled', $args ) ) {
			return new \WP_Error( 'xspeed_mcp_missing_enabled', __( 'The enabled argument is required.', 'xspeed' ), array( 'status' => 400 ) );
		}
		$on = filter_var( $args['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		if ( null === $on ) {
			return new \WP_Error( 'xspeed_mcp_invalid_enabled', __( 'The enabled argument must be true or false.', 'xspeed' ), array( 'status' => 400 ) );
		}
		return Cli_Bridge::run( 'cf', array( $on ? 'dev-on' : 'dev-off' ) );
	}

	/**
	 * Optimize database tables (distinct from clean_database, which deletes).
	 *
	 * @param array $args Unused.
	 * @return array|\WP_Error
	 */
	public static function optimize_database( array $args ) {
		unset( $args );
		return Cli_Bridge::run( 'db', array( 'optimize' ) );
	}

	/**
	 * Object cache state, or the server snippet that enables it.
	 *
	 * @param array $args detail: status|snippet.
	 * @return array|\WP_Error
	 */
	public static function get_object_cache_status( array $args ) {
		$detail = isset( $args['detail'] ) ? (string) $args['detail'] : 'status';
		$action = 'snippet' === $detail ? 'snippet' : 'status';
		return Cli_Bridge::run( 'objcache', array( $action ) );
	}

	/**
	 * Install or remove the object-cache drop-in.
	 *
	 * @param array $args enabled (bool, required).
	 * @return array|\WP_Error
	 */
	public static function toggle_object_cache( array $args ) {
		if ( ! array_key_exists( 'enabled', $args ) ) {
			return new \WP_Error( 'xspeed_mcp_missing_enabled', __( 'The enabled argument is required.', 'xspeed' ), array( 'status' => 400 ) );
		}
		$on = filter_var( $args['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		if ( null === $on ) {
			return new \WP_Error( 'xspeed_mcp_invalid_enabled', __( 'The enabled argument must be true or false.', 'xspeed' ), array( 'status' => 400 ) );
		}
		$assoc = array();
		if ( $on && ! empty( $args['takeover'] ) && filter_var( $args['takeover'], FILTER_VALIDATE_BOOLEAN ) ) {
			$assoc['takeover'] = true;
		}
		if ( ! $on && ! empty( $args['restore'] ) && filter_var( $args['restore'], FILTER_VALIDATE_BOOLEAN ) ) {
			$assoc['restore'] = true;
		}
		return Cli_Bridge::run( 'objcache', array( $on ? 'enable' : 'disable' ), $assoc );
	}

	/**
	 * List or clear stored Critical CSS.
	 *
	 * @param array $args action: list|clear.
	 * @return array|\WP_Error
	 */
	public static function manage_critical_css( array $args ) {
		$action = isset( $args['action'] ) ? (string) $args['action'] : '';
		if ( ! in_array( $action, array( 'list', 'clear' ), true ) ) {
			return new \WP_Error( 'xspeed_mcp_invalid_action', __( 'The action argument must be "list" or "clear".', 'xspeed' ), array( 'status' => 400 ) );
		}
		return Cli_Bridge::run( 'ccss', array( $action ) );
	}

	/**
	 * Preloader progress.
	 *
	 * @param array $args Unused.
	 * @return array|\WP_Error
	 */
	public static function get_preloader_status( array $args ) {
		unset( $args );
		return Cli_Bridge::run( 'preloader', array( 'status' ) );
	}

	/**
	 * Stop a running preload.
	 *
	 * @param array $args Unused.
	 * @return array|\WP_Error
	 */
	public static function stop_preloader( array $args ) {
		unset( $args );
		return Cli_Bridge::run( 'preloader', array( 'stop' ) );
	}

	/**
	 * Stored external audit runs (PSI / GTmetrix).
	 *
	 * Read-only by construction: it reads the option Score already wrote. No
	 * outbound call is made, which is what lets the Hub poll this on a
	 * schedule without spending the site owner's PSI or GTmetrix quota.
	 *
	 * @param array $args limit.
	 * @return array|\WP_Error
	 */
	public static function get_score_history( array $args ) {
		if ( ! class_exists( '\\XSpeed\\Score' ) ) {
			return new \WP_Error( 'xspeed_mcp_no_score', __( 'External scores are not available on this site.', 'xspeed' ), array( 'status' => 404 ) );
		}

		$limit = isset( $args['limit'] ) ? (int) $args['limit'] : 100;
		$limit = max( 1, min( 500, $limit ) );

		$history = \XSpeed\Score::history();

		$runs = array();
		foreach ( array_slice( $history, 0, $limit ) as $run ) {
			if ( ! is_array( $run ) ) {
				continue;
			}
			$metrics = isset( $run['metrics'] ) && is_array( $run['metrics'] ) ? $run['metrics'] : array();
			$runs[]  = array(
				'provider'   => isset( $run['provider'] ) ? (string) $run['provider'] : 'unknown',
				'ts'         => isset( $run['ts'] ) ? (int) $run['ts'] : 0,
				'url'        => isset( $run['url'] ) ? (string) $run['url'] : '',
				'strategy'   => isset( $run['strategy'] ) ? (string) $run['strategy'] : null,
				// A failed audit and a successful one that returned no score
				// both project to score null — ok is the only field that
				// tells them apart, and error says why it failed.
				'ok'         => ! empty( $run['ok'] ),
				'error'      => isset( $run['error'] ) && '' !== $run['error'] ? (string) $run['error'] : null,
				// Null, never 0: Score distinguishes "no score" from "scored
				// zero", and flattening that reports a failed audit as a
				// catastrophic result.
				'score'      => isset( $run['score'] ) && is_numeric( $run['score'] ) ? (int) $run['score'] : null,
				'metrics'    => array(
					'lcp'  => self::metric_or_null( $metrics, 'lcp' ),
					'fcp'  => self::metric_or_null( $metrics, 'fcp' ),
					'cls'  => self::metric_or_null( $metrics, 'cls' ),
					'tbt'  => self::metric_or_null( $metrics, 'tbt' ),
					'si'   => self::metric_or_null( $metrics, 'si' ),
					'ttfb' => self::metric_or_null( $metrics, 'ttfb' ),
				),
				'report_url' => self::report_url_for( $run ),
			);
		}

		return array(
			'runs'  => $runs,
			'total' => count( $history ),
		);
	}

	/**
	 * One metric as a float, or null when absent/non-numeric.
	 *
	 * @param array  $metrics Metric bag.
	 * @param string $key     Metric id.
	 */
	private static function metric_or_null( array $metrics, string $key ): ?float {
		return isset( $metrics[ $key ] ) && is_numeric( $metrics[ $key ] ) ? (float) $metrics[ $key ] : null;
	}

	/**
	 * Deep link to the provider's own report, when one exists.
	 *
	 * GTmetrix hosts a durable report per test, so its id is enough to build
	 * the link. PSI does NOT — a Lighthouse result is returned to the caller
	 * and never hosted, so there is genuinely nothing to link to and this
	 * returns null rather than inventing a URL that 404s.
	 *
	 * @param array $run One stored run.
	 */
	private static function report_url_for( array $run ): ?string {
		$provider = isset( $run['provider'] ) ? (string) $run['provider'] : '';
		if ( 'gtmetrix' !== $provider ) {
			return null;
		}
		$test_id = isset( $run['test_id'] ) ? trim( (string) $run['test_id'] ) : '';
		if ( '' === $test_id ) {
			return null;
		}
		return 'https://gtmetrix.com/reports/' . rawurlencode( $test_id );
	}

	public static function purge_url( array $args ) {
		$url = isset( $args['url'] ) ? trim( (string) $args['url'] ) : '';
		if ( '' === $url ) {
			return new \WP_Error( 'xspeed_mcp_missing_url', __( 'The url argument is required.', 'xspeed' ), array( 'status' => 400 ) );
		}
		return Cli_Bridge::run( 'cache', array( 'purge-url', $url ), array( 'cause' => __( 'AI assistant', 'xspeed' ) ) );
	}

	/**
	 * Probe the configured object-cache backend (connect + read/write).
	 *
	 * @param array $args Unused.
	 * @return array|\WP_Error
	 */
	public static function test_object_cache( array $args ) {
		unset( $args );
		return Cli_Bridge::run( 'objcache', array( 'test' ) );
	}

	/**
	 * Verify the saved Cloudflare credentials.
	 *
	 * @param array $args Unused.
	 * @return array|\WP_Error
	 */
	public static function cloudflare_verify( array $args ) {
		unset( $args );
		return Cli_Bridge::run( 'cf', array( 'verify' ) );
	}

	/**
	 * Run an external audit on any install.
	 *
	 * Shares run_pagespeed's body: that handler ALREADY falls back to
	 * `xspeed score run` when the Pro `xspeed psi` command is absent, so the
	 * engine could always do this on Free — the tool was simply dropped from
	 * the catalog before anyone could call it. The only thing missing was a
	 * name that survives on a Free install. (#147)
	 *
	 * @param array $args target / strategy / provider.
	 * @return array|\WP_Error
	 */
	public static function run_score( array $args ) {
		// `target` is the CLI's name for it (--url is a reserved WP-CLI global,
		// so the score command deliberately uses --target). Accept both here
		// and normalise, so an assistant that guessed `url` still works.
		if ( ! empty( $args['target'] ) && empty( $args['url'] ) ) {
			$args['url'] = (string) $args['target'];
		}
		return self::run_pagespeed( $args );
	}

	/**
	 * Run an external performance audit. Prefers the Pro engine when present,
	 * otherwise drives Free's own score command.
	 *
	 * @param array $args { url?:string, strategy?:string, provider?:string, force?:bool }.
	 * @return array|\WP_Error
	 */
	public static function run_pagespeed( array $args ) {
		$options = array();
		if ( ! empty( $args['url'] ) ) {
			$options['url'] = (string) $args['url'];
		}
		if ( ! empty( $args['strategy'] ) ) {
			$options['strategy'] = (string) $args['strategy'];
		}
		// Advertised in run_score's schema, and the Free score handler already
		// branches on it (ScoreModule::cli_handler reads $assoc['provider']),
		// so dropping it here meant a GTmetrix request ran a PSI audit and
		// reported ok:true — spending the wrong provider's quota with nothing
		// in the response to say so. (QA B1 on #162)
		if ( ! empty( $args['provider'] ) ) {
			$options['provider'] = (string) $args['provider'];
		}
		// Was reachable only via the generated xspeed_psi alias, which this
		// change removes — so it moves onto the typed tool rather than being
		// lost with it.
		if ( ! empty( $args['force'] ) && filter_var( $args['force'], FILTER_VALIDATE_BOOLEAN ) ) {
			$options['force'] = true;
		}

		/*
		 * Prefer the richer Pro engine when it's installed; otherwise drive
		 * Free's own score command. Same tool name either way — an assistant
		 * asking for a PageSpeed audit shouldn't have to know which tier the
		 * site runs, and the two write to the same run history.
		 *
		 * EXCEPT when a provider was named that the Pro engine cannot serve.
		 * `xspeed psi` is PageSpeed-only: it declares no --provider and
		 * discards the option, so preferring it purely because it exists made
		 * `provider: "gtmetrix"` run PSI and answer ok:true — the same silent
		 * wrong-provider bug this tool just fixed on Free, reappearing only on
		 * Pro. A site that configures GTmetrix would have stopped getting it
		 * the moment Pro activated. Free's `score` command reads $assoc
		 * ['provider'] and branches, so route there instead. (QA R1 on #162)
		 */
		$wants_non_psi = isset( $options['provider'] ) && 'psi' !== strtolower( (string) $options['provider'] );
		if ( isset( Cli_Bridge::commands()['xspeed psi'] ) && ! $wants_non_psi ) {
			return Cli_Bridge::run( 'psi', array(), $options );
		}

		// The Free `score` command reads --target, not --url: `url` is a
		// reserved WP-CLI global, so a value passed as `url` never reaches the
		// handler and the requested page is silently ignored in favour of the
		// default. Translate rather than passing it through. (#147)
		if ( isset( $options['url'] ) ) {
			$options['target'] = $options['url'];
			unset( $options['url'] );
		}
		return Cli_Bridge::run( 'score', array( 'run' ), $options );
	}

	/**
	 * Generate Critical CSS (Pro).
	 *
	 * The tool took no arguments, so it could only build the home page's
	 * blob, while `wp xspeed ccss generate --page-url` could target any page.
	 * Passed as `page-url`: `url` is a WP-CLI global the command never sees
	 * from a real command line. (#559)
	 *
	 * @param array $args { url?:string } Full URL or site path.
	 * @return array|\WP_Error
	 */
	public static function generate_critical_css( array $args ) {
		$options = array();
		if ( ! empty( $args['url'] ) ) {
			$url = trim( (string) $args['url'] );
			// A site path is a page on this site, as it is for run_pagespeed.
			if ( '/' === substr( $url, 0, 1 ) && '//' !== substr( $url, 0, 2 ) ) {
				$url = home_url( $url );
			} elseif ( ! preg_match( '#^https?://#i', $url ) ) {
				$url = ''; // `about/`, `//host/x`: neither a path nor a full URL.
			}
			$url = '' === $url ? '' : esc_url_raw( $url, array( 'http', 'https' ) );
			// Only pages of this site. A render spends the site's quota, and
			// another host is not a page this site's Critical CSS can serve.
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( '' !== $url && strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) !== $host ) {
				$url = '';
			}
			// Refused rather than dropped: an empty value would quietly
			// build the home page and report success for the wrong page.
			if ( '' === $url ) {
				return new \WP_Error( 'xspeed_mcp_invalid_url', __( 'The url argument must be a page on this site, as a full http(s) URL or a path starting with /.', 'xspeed' ), array( 'status' => 400 ) );
			}
			$options['page-url'] = $url;
		}
		return Cli_Bridge::run( 'ccss', array( 'generate' ), $options );
	}

	/**
	 * Build a JSON Schema object node.
	 *
	 * @param array    $properties Property map.
	 * @param string[] $required   Required property names.
	 */
	private static function object_schema( array $properties, array $required ): array {
		$schema = array(
			'type'       => 'object',
			'properties' => (object) $properties,
		);
		if ( ! empty( $required ) ) {
			$schema['required'] = array_values( $required );
		}
		return $schema;
	}
}
