<?php
/**
 * Health module — read-only diagnostic surface for the dashboard.
 *
 * No settings_schema (this is a status panel, not a configuration
 * surface). The React side renders a custom panel (HealthCard, declared
 * via `ui_metadata.custom_panel`) instead of going through ModulePanel's
 * schema-driven path.
 *
 * Data sources are all existing services:
 *   - Health::checks()          — diagnostic rows
 *   - Cache::get_stats()        — cached_pages / size / last_purge /
 *                                  hits_24h / misses_24h / hit_ratio
 *   - Hit_Counter::buckets()    — 24 hourly buckets for the sparkline
 *   - Activity_Log::entries()   — newest-first event log
 *
 * Tier: Free (per FEATURES.md "Cache Insights" — Cache Performance +
 * Last 24h chart are Free; Recommendations + Frequently-missed-URLs
 * stay Pro).
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Health;

defined( 'ABSPATH' ) || exit;

use XSpeed\Activity_Log;
use XSpeed\Cache;
use XSpeed\Health;
use XSpeed\Hit_Counter;
use XSpeed\Module;

final class HealthModule extends Module {

	public const SLUG    = 'health';
	public const TIER    = self::TIER_FREE;
	public const VERSION = '1.0.0';

	/**
	 * Surface the most important diagnostics in WordPress's built-in
	 * Site Health screen (Tools → Site Health → Status). Admins who
	 * never open the xSpeed dashboard still get a heads-up when
	 * static-rewrite is missing on Apache/LiteSpeed or when the nginx
	 * snippet hasn't been pasted yet — both lead to a 5-10× slowdown
	 * vs the optimal cache hit path.
	 */
	public function boot(): void {
		add_filter( 'site_status_tests', array( $this, 'register_site_status_tests' ) );

		// Out-of-band refresh of the Set-Cookie probe. Health::checks()
		// only ever reads the cached verdict, so the HTTP round-trip
		// happens here instead of inside a request the user waits on.
		add_action( \XSpeed\Cookie_Inspector::CRON_HOOK, array( $this, 'refresh_cookie_probe' ) );

		// Same pattern for the edge-mode probe: the two round-trips run from
		// cron. The page it requests is answered on `init`, which
		// Plugin::init() hooks, so a page view need not boot this module
		// (#1180).
		add_action( \XSpeed\Edge_Mode_Probe::CRON_HOOK, array( $this, 'refresh_edge_mode_probe' ) );
	}

	/** Cron callback: ask the edge whether it obeys "do not store". */
	public function refresh_edge_mode_probe(): void {
		\XSpeed\Edge_Mode_Probe::run();
	}

	/** Cron callback: perform the real (blocking) probe off-request. */
	public function refresh_cookie_probe(): void {
		\XSpeed\Cookie_Inspector::probe( true );
	}

	public function register_site_status_tests( array $tests ): array {
		$tests['direct']['xspeed_static_rewrite'] = array(
			'label' => __( 'xSpeed static-rewrite cache', 'xspeed' ),
			'test'  => array( $this, 'site_status_static_rewrite' ),
		);
		return $tests;
	}

	/**
	 * Site Health test row. Reports green when the .htaccess block is
	 * present (Apache/LiteSpeed) or yellow with the nginx snippet
	 * embedded when nginx is detected. Skipped entirely when cache is
	 * disabled — no point telling the user to install a rewrite they
	 * haven't opted into.
	 */
	/**
	 * Decide what the nginx static rewrite is actually doing.
	 *
	 * Extracted so the ordering is testable without a WordPress bootstrap,
	 * and so Site Health and the dashboard Health panel cannot drift apart
	 * again — the whole point of #480.
	 *
	 * Returns one of: 'active', 'mobile_separate', 'skipped_nonce',
	 * 'unverified', 'required'.
	 *
	 * @param array<string, mixed> $probe        probe_static_rewrite() result.
	 * @param string               $block_reason A known refusal, or ''.
	 */
	public static function nginx_rewrite_verdict( array $probe, string $block_reason ): string {
		$is_active    = (bool) ( $probe['active'] ?? false );
		$inconclusive = (bool) ( $probe['inconclusive'] ?? false );

		// A known refusal OUTRANKS the probe. probe_static_rewrite() writes
		// its own file under the static-cache dir and fetches that, which
		// succeeds whenever the server can serve a static file at all — even
		// when no real page is on the static path. It also outranks
		// "inconclusive", so a blocked rewrite whose probe merely failed to
		// complete is reported as the refusal it is. (FBS-83145)
		if ( '' !== $block_reason ) {
			if ( 'mobile_separate' === $block_reason ) {
				return 'mobile_separate';
			}
			if ( 'skipped_nonce' === $block_reason ) {
				return 'skipped_nonce';
			}
			return 'required';
		}

		if ( $is_active ) {
			return 'active';
		}

		// The probe never reached a verdict (blocked loopback, self-signed
		// cert, timeout, a CDN/WAF answering instead of the origin). That is
		// not evidence the config is wrong, and must not produce a
		// "paste this snippet" banner. (FBS-84012, #480)
		return $inconclusive ? 'unverified' : 'required';
	}

	public function site_status_static_rewrite(): array {
		$result = array(
			'label'       => __( 'xSpeed static-rewrite cache is active', 'xspeed' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Performance', 'xspeed' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Cache hits bypass PHP for ~5-15ms TTFB.', 'xspeed' ) . '</p>',
			'test'        => 'xspeed_static_rewrite',
		);

		$cache_enabled = (bool) ( \XSpeed\Settings::get()['cache_enabled'] ?? false );
		if ( ! $cache_enabled ) {
			$result['label']       = __( 'xSpeed cache is disabled', 'xspeed' );
			$result['status']      = 'recommended';
			$result['description'] = '<p>' . esc_html__( 'Enable the page cache in the xSpeed dashboard to start serving cached HTML for non-logged-in visitors.', 'xspeed' ) . '</p>';
			return $result;
		}

		$server_type = \XSpeed\Server::type();
		if ( \XSpeed\Server::APACHE === $server_type || \XSpeed\Server::LITESPEED === $server_type ) {
			// Only call the block "missing" when it is genuinely absent by
			// accident. When static_rewrite_allowed() deliberately refused it,
			// "toggle Enable Cache off and on" cannot reinstall anything —
			// the same condition suppresses the write and auto_heal() strips
			// the block again on the next admin load. Explain the real cause.
			$block_reason = \XSpeed\Cache::static_rewrite_block_reason();
			if ( 'litespeed_dropin' === $block_reason ) {
				// The intended LiteSpeed default (#509) — 'good', not a nag:
				// hits are visible and counted, and the faster path is a
				// deliberate opt-in, not a missing config.
				$result['label']       = __( 'xSpeed is serving cache hits through PHP (LiteSpeed)', 'xspeed' );
				$result['status']      = 'good';
				$result['description'] = '<p>' . esc_html__( 'Caching is working — hits are served by the xSpeed drop-in and tagged X-XSpeed-Cache: HIT (php), so every hit is visible and counted. LiteSpeed\'s .htaccess engine cannot tag or log statically served files, so this is the default. To serve hits straight from the web server with no PHP (at the cost of that tagging and counting), turn on LiteSpeed Static Fast Path in xSpeed\'s Cache settings.', 'xspeed' ) . '</p>';
			} elseif ( 'no_mod_headers' === $block_reason ) {
				$result['label']       = __( 'xSpeed is serving cache hits through PHP', 'xspeed' );
				$result['status']      = 'recommended';
				$result['description'] = '<p>' . esc_html__( 'Caching is working — hits are served by the xSpeed drop-in and tagged X-XSpeed-Cache: HIT (php). The faster .htaccess fast path is off because Apache\'s mod_headers module is not loaded, without which a static hit could not be tagged or counted. Enable mod_headers (a2enmod headers on Debian/Ubuntu, then restart Apache) to shave roughly 20-30ms off each cache hit.', 'xspeed' ) . '</p>';
			} elseif ( 'mobile_separate' === $block_reason ) {
				$result['label']       = __( 'xSpeed static rewrite is off (Separate Mobile Cache)', 'xspeed' );
				$result['status']      = 'recommended';
				$result['description'] = '<p>' . esc_html__( 'Separate Mobile Cache is on, so cache hits are served by the PHP drop-in to keep per-device HTML correct. Turn Separate Mobile Cache off if your site serves the same HTML to every device to regain the faster static path.', 'xspeed' ) . '</p>';
			} elseif ( '' === $block_reason && ! \XSpeed\Cache::rewrite_installed() ) {
				// Apache, or LiteSpeed with the Static Fast Path opt-in on
				// (#509) — either way the block SHOULD be there and is not.
				$result['label']       = __( 'xSpeed .htaccess rewrite block is missing', 'xspeed' );
				$result['status']      = 'recommended';
				$result['description'] = '<p>' . esc_html__( 'Without the static-rewrite block, cache hits go through the PHP drop-in (~85ms TTFB) instead of the web server (~5-15ms). Toggle Enable Cache off and on in xSpeed to reinstall the block.', 'xspeed' ) . '</p>';
			}
			return $result;
		}

		if ( \XSpeed\Server::NGINX === $server_type ) {
			// Ask the same question the dashboard Health panel asks, the same
			// way. This test used to return "config required" unconditionally,
			// so every correctly-configured nginx site — every xCloud site,
			// where the panel installs the block for you — was told to paste a
			// snippet it already had, and re-running the check never cleared
			// it. Worse, the dashboard said the opposite at the same moment.
			// Reuse probe_static_rewrite() + the refusal reasons so the two
			// surfaces cannot disagree. (#480)
			$probe        = \XSpeed\Cache::probe_static_rewrite( true );
			$probe_reason = (string) ( $probe['reason'] ?? '' );

			$block_reason = \XSpeed\Cache::static_rewrite_block_reason();
			$skip         = \XSpeed\Cache::last_static_skip();
			if ( '' === $block_reason && ! empty( $skip['reason'] ) ) {
				$block_reason = 'skipped_' . (string) $skip['reason'];
			}

			switch ( self::nginx_rewrite_verdict( $probe, $block_reason ) ) {
				case 'active':
					$result['label']       = __( 'xSpeed nginx static rewrite is active', 'xspeed' );
					$result['status']      = 'good';
					$result['description'] = '<p>' . esc_html__( 'nginx is serving cache hits directly — PHP is bypassed (~5-15ms TTFB). No action needed.', 'xspeed' ) . '</p>';
					return $result;

				case 'mobile_separate':
					$result['label']       = __( 'xSpeed static rewrite is off (Separate Mobile Cache)', 'xspeed' );
					$result['status']      = 'recommended';
					$result['description'] = '<p>' . esc_html__( 'Separate Mobile Cache is on, so cache hits are served by the PHP drop-in to keep per-device HTML correct. Turn Separate Mobile Cache off if your site serves the same HTML to every device to regain the faster static path.', 'xspeed' ) . '</p>';
					return $result;

				case 'skipped_nonce':
					$result['label']       = __( 'xSpeed is serving cache hits through PHP (pages contain nonces)', 'xspeed' );
					$result['status']      = 'recommended';
					$result['description'] = '<p>' . esc_html__( 'Your nginx config is correct, but pages are not reaching the static cache, so hits are served by PHP. They contain nonces, and a static file is served with no PHP — nothing could ever refresh them, so every anonymous form on the page would break once they expire. Keeping these pages on PHP is deliberate.', 'xspeed' ) . '</p>';
					return $result;

				case 'unverified':
					// The probe never reached a verdict (blocked loopback,
					// self-signed cert, timeout, a CDN/WAF answering instead of
					// the origin). Not evidence the config is wrong, so don't
					// say "required" and don't dump a snippet the user has
					// probably already pasted. (FBS-84012, and why #480 was filed.)
					$result['label']  = __( 'xSpeed could not verify the nginx static rewrite', 'xspeed' );
					$result['status'] = 'recommended';
					if ( ! empty( $probe['unconfirmed'] ) ) {
						// The round trip worked; "the check did not complete"
						// and "once the site can reach itself" would be wrong
						// here. What is missing is the marker, and pasting the
						// current snippet adds it. (#897)
						$result['description'] = '<p>' . esc_html__( 'The test file was served without PHP, but the response had no X-XSpeed-Rules marker and no ETag, so xSpeed cannot tell whether nginx or PHP served it. Paste the current xSpeed snippet into your server { } block again and reload nginx, so nginx sends the marker.', 'xspeed' ) . '</p>';
						return $result;
					}
					$result['description'] = '<p>' . esc_html(
						sprintf(
							/* translators: %s: the reason the probe could not complete. */
							__( 'The check itself did not complete, so this is not evidence that your config is wrong — if you have already pasted the snippet it may well be working. Reason: %s', 'xspeed' ),
							$probe_reason
						)
					) . '</p>';
					return $result;
			}

			$snippet               = \XSpeed\Cache::nginx_snippet();
			$result['label']       = __( 'xSpeed nginx server config required', 'xspeed' );
			$result['status']      = 'recommended';
			$result['description'] = '<p>' . esc_html__( 'xSpeed can\'t write nginx config from PHP. Paste this snippet into your site\'s server { } block, then reload nginx so cache hits serve without booting PHP:', 'xspeed' ) . '</p>'
				. '<pre style="white-space:pre;overflow-x:auto;background:#f6f7f7;border:1px solid #c3c4c7;border-radius:4px;padding:12px;font-size:12px;line-height:1.4;">'
				. esc_html( (string) $snippet )
				. '</pre>';
			return $result;
		}

		// Unknown / IIS — no server-level rewrite path available; PHP
		// drop-in is the best we can offer. Don't flag as broken.
		$result['label']       = __( 'xSpeed PHP drop-in cache active', 'xspeed' );
		$result['status']      = 'recommended';
		$result['description'] = '<p>' . esc_html__( 'Static-rewrite caching needs Apache, LiteSpeed, or nginx. The PHP drop-in is still serving cache hits at ~85ms TTFB on this server.', 'xspeed' ) . '</p>';
		return $result;
	}

	public function ui_metadata(): array {
		return array(
			'label'        => __( 'Health', 'xspeed' ),
			'icon'         => 'HeartPulse',
			'description'  => __( 'Checks for problems and shows how often visitors get cached pages.', 'xspeed' ),
			// Health is the single host page for all Insights (FBS-83633):
			// a Recommendations action card + Cache / Visitors / PageSpeed
			// tabs. HealthPanel renders the Free cache diagnostics (the old
			// HealthCard) as the Cache tab and hosts the Pro insight panels
			// as the other tabs via ProSlot.
			'custom_panel' => 'HealthPanel',
			'group'        => 'insights',
		);
	}

	// No settings — explicit empty so Module::rest_routes() doesn't
	// auto-wire the schema-driven GET+POST.
	public function settings_schema(): array {
		return array();
	}

	public function rest_routes(): array {
		return array(
			array(
				'path'     => '/',
				'methods'  => 'GET',
				'callback' => array( $this, 'rest_get_payload' ),
			),
		);
	}

	public function cli_commands(): array {
		return array(
			array(
				'name'      => 'xspeed health',
				'risk'      => 'read',
				'callback'  => array( $this, 'cli_handler' ),
				'shortdesc' => 'Print diagnostic checks + cache stats + recent activity.',
				'ai_hint'   => 'Full diagnostic sweep: what is misconfigured or degraded on this site right now, plus cache stats and recent activity. The best FIRST call for open-ended "why is my site slow" or "is anything wrong" questions.',
				'synopsis'  => array(),
			),
			array(
				'name'      => 'xspeed recommend',
				'risk'      => array( '' => 'read', 'list' => 'read', 'apply' => 'write' ),
				'callback'  => array( $this, 'cli_recommend' ),
				'shortdesc' => 'List ranked next-best-action recommendations, or apply one by id.',
				'ai_hint'   => 'The ranked list of what to do next to make this site faster, and the way to apply one. Use when asked "what should I improve" or "what\'s the biggest win" — each item is actionable and ordered by impact.',
				'synopsis'  => array(
					array(
						'type'     => 'positional',
						'name'     => 'action',
						'options'  => array( 'list', 'apply' ),
						'optional' => true,
					),
					array(
						'type'     => 'positional',
						'name'     => 'id',
						'optional' => true,
					),
				),
			),
		);
	}

	/** CLI: `wp xspeed recommend [list|apply <id>]` — MCP-reachable via run_command. */
	public function cli_recommend( array $args, array $assoc ): void {
		$action = isset( $args[0] ) ? (string) $args[0] : 'list';

		if ( 'apply' === $action ) {
			$id = isset( $args[1] ) ? (string) $args[1] : '';
			if ( '' === $id ) {
				\WP_CLI::error( 'Usage: wp xspeed recommend apply <id>' );
				return;
			}
			$result = \XSpeed\Recommendations::apply( $id );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( $result->get_error_message() );
				return;
			}
			\WP_CLI::success( sprintf( 'Applied "%s". %d recommendation(s) remain.', $id, count( $result['recommendations'] ) ) );
			return;
		}

		$recs = \XSpeed\Recommendations::all();
		if ( empty( $recs ) ) {
			\WP_CLI::success( 'No recommendations — configuration looks healthy.' );
			return;
		}
		foreach ( $recs as $i => $rec ) {
			$fixable = 'apply' === ( $rec['action']['type'] ?? '' ) ? ' (one-click: wp xspeed recommend apply ' . $rec['id'] . ')' : '';
			\WP_CLI::log( sprintf( '%d. [%s] %s — %s%s', $i + 1, $rec['id'], $rec['title'], $rec['detail'], $fixable ) );
		}
	}

	/**
	 * Single endpoint that backs the dashboard panel. Refreshed lazily by
	 * the React side; cheap enough that aggregating into one response is
	 * the right call (the buckets array is at most 24 entries; activity
	 * is capped at 50).
	 */
	public function rest_get_payload( \WP_REST_Request $request ) {
		return rest_ensure_response( $this->payload() );
	}

	public function payload(): array {
		return array(
			'checks'   => Health::checks(),
			'stats'    => Cache::get_stats(),
			'buckets'  => Hit_Counter::buckets(),
			'activity' => Activity_Log::entries(),
		);
	}

	public function cli_handler( array $args, array $assoc ): void {
		$payload = $this->payload();
		\WP_CLI::log( '== Checks ==' );
		foreach ( $payload['checks'] as $c ) {
			\WP_CLI::log( sprintf( '[%s] %s — %s', strtoupper( $c['tone'] ), $c['label'], $c['detail'] ) );
		}
		\WP_CLI::log( '' );
		\WP_CLI::log( '== Stats (24h) ==' );
		\WP_CLI::log( sprintf( 'Hits %d · Misses %d · Hit ratio %.2f%%', $payload['stats']['hits_24h'], $payload['stats']['misses_24h'], $payload['stats']['hit_ratio'] * 100 ) );
		\WP_CLI::log( '' );
		\WP_CLI::log( '== Recent activity ==' );
		foreach ( array_slice( $payload['activity'], 0, 10 ) as $e ) {
			\WP_CLI::log( sprintf( '%s [%s] %s', gmdate( 'Y-m-d H:i:s', $e['ts'] ), $e['severity'], $e['message'] ) );
		}
	}
}
