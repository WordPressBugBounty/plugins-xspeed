<?php
/**
 * Uninstall handler — deletes options, cache, and drop-in.
 *
 * @package XSpeed
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

xspeed_uninstall_object_cache();
xspeed_uninstall_cleanup();

/**
 * Turn xSpeed's object cache off the way its Disable button does: drop-in
 * removed, xSpeed's wp-config.php block taken out (a host's own defines in
 * it stay), sidecar deleted and this site's Redis keys deleted. Deleting
 * the plugin left all of them, so its object-cache.php kept serving with
 * the Redis password in wp-config.php, and another object-cache plugin
 * refused to install its own. It runs before the settings rows below are
 * deleted, since Disable reads them to know which lines and keys are
 * xSpeed's. (#1130)
 */
function xspeed_uninstall_object_cache() {
	$dropin = WP_CONTENT_DIR . '/object-cache.php';
	$head   = is_readable( $dropin ) ? (string) file_get_contents( $dropin, false, null, 0, 8192 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local drop-in header, uninstall.
	$config = file_exists( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( ABSPATH ) . '/wp-config.php';
	$text   = is_readable( $config ) ? (string) file_get_contents( $config ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local wp-config.php, uninstall.
	$ours   = false !== strpos( $head, 'XSPEED_OBJECT_CACHE_DROPIN' );
	if ( ! $ours && false === strpos( $text, 'XSPEED_OC_' ) && ! file_exists( WP_CONTENT_DIR . '/xspeed-object-cache.php' ) ) {
		return;
	}
	// uninstall.php runs without the plugin loaded. The main file only
	// defines constants and registers the autoloader and hooks here; its
	// plugins_loaded boot has already passed for this request.
	if ( ! defined( 'XSPEED_DIR' ) ) {
		require_once __DIR__ . '/xspeed.php';
	}
	if ( ! class_exists( '\XSpeed\Object_Cache' ) || ! class_exists( '\XSpeed\Module_Registry' ) || ! class_exists( '\XSpeed\Modules\ObjectCache\ObjectCacheModule' ) ) {
		return;
	}
	if ( ! \XSpeed\Module_Registry::has( 'object-cache' ) ) {
		// Its settings schema gives Disable the defaults it builds the
		// block lines from.
		\XSpeed\Module_Registry::register( new \XSpeed\Modules\ObjectCache\ObjectCacheModule() );
	}
	$opts = class_exists( '\XSpeed\Settings_Manager' ) ? (array) \XSpeed\Settings_Manager::get( 'object-cache' ) : array();
	try {
		\XSpeed\Object_Cache::disable();
	} catch ( \Throwable $e ) {
		return;
	}
	// Disable deletes the keys again at shutdown, reading the settings to
	// know their prefix; by then uninstall has deleted them. The prefix
	// read now is used instead.
	remove_action( 'shutdown', array( 'XSpeed\Object_Cache', 'purge_live_namespace' ), PHP_INT_MAX );
	if ( 'redis' === (string) ( $opts['backend'] ?? 'redis' ) ) {
		// WordPress deletes the plugin folder before shutdown, so the
		// autoloader cannot load these then: the purge fataled and every key
		// of the site stayed (QA on #1130). Load them while the files exist.
		foreach ( array( 'Redis_Client', 'Redis_Topology' ) as $class ) {
			if ( ! class_exists( '\\XSpeed\\' . $class ) ) {
				return;
			}
		}
		add_action(
			'shutdown',
			static function () use ( $opts ): void {
				\XSpeed\Object_Cache::purge_namespace( $opts );
			},
			PHP_INT_MAX
		);
	}
}

/**
 * Run all uninstall cleanup. Wrapped in a function so locals don't pollute global scope.
 */
function xspeed_uninstall_cleanup() {
	if ( class_exists( '\XSpeed\Edge_Hold_Health', false ) ) {
		\XSpeed\Edge_Hold_Health::begin_teardown();
	}
	/*
	 * Everything here is ours to delete. `wpdeveloper_xspeed_offer` is NOT — it
	 * is the site's answer about whether it wants this plugin, written by
	 * whichever WPDeveloper plugin offered it. Removing xSpeed is itself an
	 * answer — the siblings read it as one, from that row plus the absent plugin
	 * files. Deleting it here would make every one of them offer xSpeed again to
	 * the user who just took it off.
	 * See docs/guides/installing-from-another-plugin.md.
	 */
	// `wp plugin uninstall --deactivate` runs this with the plugin loaded.
	// Deleting a module row would then fire the settings-change purge, which
	// writes the activity log and stats back after they are deleted below.
	foreach ( array( 'updated_option', 'added_option', 'deleted_option' ) as $hook ) {
		remove_action( $hook, array( 'XSpeed\Cache', 'on_module_settings_change' ), 10 );
	}

	// Runs $fn once per site of a network, switched to it, so `delete_option()`
	// and `$wpdb->options` are that site's. get_sites() is paged, so a network
	// of any size is covered, and it filters nothing by default, so archived,
	// spam and deleted sites are visited too.
	$xspeed_each_site = static function ( callable $fn ): void {
		if ( ! is_multisite() ) {
			$fn();
			return;
		}
		$offset = 0;
		do {
			$ids = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				$fn();
				restore_current_blog();
			}
			$offset += 100;
		} while ( count( $ids ) === 100 );
	};

	/*
	 * Per-module rows, for the modules THIS plugin ships. The slugs are read
	 * out of the module files rather than kept as a list here, so a module
	 * added later cannot leave its row behind; and only Free's, because
	 * xspeed-pro keeps its own rows under the same prefix and a Free uninstall
	 * is not a decision about Pro's settings.
	 *
	 * These have to go. The conflict-safe profile writes an explicit `false`
	 * into every one of them when another plugin owns the page cache, and
	 * seeding on the next install only fills ABSENT keys — so a row that
	 * survived uninstall kept every switch off on a site that had since been
	 * cleared, with no way back but the dashboard (PR #295 review).
	 *
	 * Every site of a network keeps its own copy. `xspeed_module_mcp` holds
	 * that site's MCP pairing token, so a child site whose row survived let
	 * the old client back in as soon as the plugin was activated again (#458).
	 */
	$module_slugs = array();
	foreach ( glob( __DIR__ . '/includes/modules/*/*Module.php' ) ?: array() as $module_file ) {
		$source = @file_get_contents( $module_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own plugin file, uninstall.
		if ( is_string( $source ) && preg_match( "/const\s+SLUG\s*=\s*'([^']+)'/", $source, $m ) ) {
			$module_slugs[] = $m[1];
		}
	}
	$xspeed_each_site(
		static function () use ( $module_slugs ): void {
			delete_option( 'xspeed_options' );
			foreach ( $module_slugs as $slug ) {
				delete_option( 'xspeed_module_' . $slug );
			}
			// What the settings above produced on this site: its activity
			// log, stats and the MCP lockout generation.
			delete_option( 'xspeed_activity_log' );
			delete_option( 'xspeed_stats' );
			delete_option( 'xspeed_data_version' );
			delete_option( 'xspeed_mcp_rl_gen' );
		}
	);
	delete_option( 'xspeed_overridden_constants' );
	delete_option( 'xspeed_edge_hold_health' );
	if ( ! is_multisite() ) { delete_option( 'xspeed_edge_hold_generation' ); }
	delete_option( 'xspeed_security_edge_pending' );
	delete_site_option( 'xspeed_security_network_purged_1_4_3' );
	delete_option( 'xspeed_security_purge_attempt_1_4_3' );
	delete_site_option( 'xspeed_security_purge_attempt_1_4_3' );
	// The 1.5.1 min/ sweep's done flag and last try, kept per network
	// with update_site_option().
	delete_site_option( 'xspeed_min_outputs_cleared_1_5_1' );
	delete_site_option( 'xspeed_min_outputs_attempt_1_5_1' );
	delete_site_option( 'xspeed_oc_written_lines' );
	delete_site_option( 'xspeed_oc_host_lines' );
	if ( is_multisite() ) {
		$offset = 0;
		do {
			$ids = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
			foreach ( $ids as $id ) {
				delete_blog_option( $id, 'xspeed_edge_hold_health' );
				delete_blog_option( $id, 'xspeed_oc_reclaim' );
				delete_blog_option( $id, 'xspeed_oc_generation_drain' );
				switch_to_blog( $id );
				wp_unschedule_hook( 'xspeed_oc_reclaim' );
				wp_unschedule_hook( 'xspeed_oc_generation_drain' );
				wp_unschedule_hook( 'xspeed_oc_extension_expiry' );
				restore_current_blog();
				delete_blog_option( $id, 'xspeed_oc_dropin_synced' );
				delete_blog_option( $id, 'xspeed_oc_sync_attempts' );
				delete_blog_option( $id, 'xspeed_oc_sync_target' );
				delete_blog_option( $id, 'xspeed_oc_sync_last_attempt' );
				delete_blog_option( $id, 'xspeed_oc_sync_last_error' );
				// Any site's admin page rewrites the extension list, so every
				// site can hold these rows.
				delete_blog_option( $id, 'xspeed_oc_installed' );
				delete_blog_option( $id, 'xspeed_oc_write_refused' );
				delete_blog_option( $id, 'xspeed_oc_written_lines' );
				delete_blog_option( $id, 'xspeed_oc_host_lines' );
				delete_blog_option( $id, 'xspeed_oc_extensions' );
				delete_blog_option( $id, 'xspeed_oc_extension_failure' );
				delete_blog_option( $id, 'xspeed_oc_extension_expires' );
				delete_blog_option( $id, 'xspeed_oc_flush_log' );
				delete_blog_option( $id, 'xspeed_oc_eviction_readings' );
				delete_blog_option( $id, 'xspeed_security_edge_pending' );
				delete_blog_option( $id, 'xspeed_security_purge_attempt_1_4_3' );
			}
			$offset += 100;
		} while ( count( $ids ) === 100 );
		// Plugin files are shared by every network in this installation.
		$offset = 0;
		do {
			$networks = get_networks( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
			foreach ( $networks as $network_id ) {
				delete_blog_option( get_main_site_id( $network_id ), 'xspeed_edge_hold_generation' );
				delete_network_option( $network_id, 'xspeed_security_network_purged_1_4_3' );
				delete_network_option( $network_id, 'xspeed_security_purge_attempt_1_4_3' );
				delete_network_option( $network_id, 'xspeed_min_outputs_cleared_1_5_1' );
				delete_network_option( $network_id, 'xspeed_min_outputs_attempt_1_5_1' );
			}
			$offset += 100;
		} while ( count( $networks ) === 100 );
	}
	// Rows each site keeps in its own options table, cron and score table.
	// They ran on the current site only, so on a network every other site
	// kept them (#1155 review).
	$xspeed_each_site( 'xspeed_uninstall_site_rows' );
	if ( defined( 'WP_CONTENT_DIR' ) && file_exists( WP_CONTENT_DIR . '/xspeed-object-cache-extensions.php' ) ) {
		wp_delete_file( WP_CONTENT_DIR . '/xspeed-object-cache-extensions.php' );
	}
	// Per-user, so it needs the meta sweep rather than delete_option: every
	// admin who ever confirmed they pasted the server rules has one.
	if ( function_exists( 'delete_metadata' ) ) {
		delete_metadata( 'user', 0, 'xspeed_nginx_rules_copied', '', true );
		// Each admin's Hub link. With it gone a reinstall starts detached, so
		// no old link keeps a restored grant key usable.
		delete_metadata( 'user', 0, 'xspeed_hub_link', '', true );
	}
	// Third_Party_Assets keeps its index, cron events and copied files for each
	// site, so a network uninstall visits every site.
	$xspeed_each_site(
		static function (): void {
			delete_option( 'xspeed_tpa_index' );
			wp_clear_scheduled_hook( 'xspeed_tpa_fetch' );
			wp_clear_scheduled_hook( 'xspeed_tpa_refresh' );
			wp_clear_scheduled_hook( 'xspeed_tpa_refresh', array( 'followup' ) );
			// The Hub's grant-signing key and attached flag are kept per site.
			// Left behind, a reinstall could report Hub installs as allowed
			// with the old key before any new attach (#958 review).
			delete_option( 'xspeed_hub_grant_key' );
			delete_option( 'xspeed_hub_grant_key_owner' );
			delete_option( 'xspeed_hub_site_attached' );
			delete_option( 'xspeed_hub_links_per_blog' );
			// On multisite each site keeps its admins' Hub links under its own
			// table prefix (Mcp_Hub::link_key()).
			global $wpdb;
			if ( is_multisite() && function_exists( 'delete_metadata' ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) ) {
				delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'xspeed_hub_link', '', true );
			}
			// The site's own plugin management request: its keypair and
			// nonce, kept per site (xspeed-hub#732).
			delete_option( 'xspeed_hub_pm_request' );
			delete_option( 'xspeed_hub_pm_daily_checked' );
			wp_clear_scheduled_hook( 'xspeed_hub_pm_request' );
			wp_clear_scheduled_hook( 'xspeed_hub_pm_request_daily' );
			// Each site keeps its own download opt-in, accepted rules and
			// refresh events (#1048). The module row loop above reaches only
			// the current site, and a surviving subsite opt-in came back
			// switched on after a reinstall without being asked again.
			delete_option( 'xspeed_compat_rules' );
			delete_option( 'xspeed_module_compat-rules' );
			wp_unschedule_hook( 'xspeed_compat_rules_refresh' );
		}
	);
	// The rows #458 listed, the MCP OAuth secrets first. Per site, like the
	// Hub rows above.
	$xspeed_each_site( 'xspeed_uninstall_leftover_rows' );

	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	WP_Filesystem();
	global $wp_filesystem;
	if ( ! $wp_filesystem ) {
		return;
	}

	$cache_dir = WP_CONTENT_DIR . '/cache/xspeed';
	if ( $wp_filesystem->is_dir( $cache_dir ) ) {
		$wp_filesystem->delete( $cache_dir, true );
	}

	// Copied third-party files. Unlike the hit log, nothing outside the plugin
	// points at this directory, so it is removed whole, on every site.
	$xspeed_each_site(
		static function () use ( $wp_filesystem ): void {
			if ( ! function_exists( 'wp_upload_dir' ) ) {
				return;
			}
			$tpa_uploads = wp_upload_dir( null, false );
			if ( is_array( $tpa_uploads ) && empty( $tpa_uploads['error'] ) && ! empty( $tpa_uploads['basedir'] ) ) {
				$tpa_dir = rtrim( (string) $tpa_uploads['basedir'], '/' ) . '/xspeed/proxied';
				if ( $wp_filesystem->is_dir( $tpa_dir ) ) {
					$wp_filesystem->delete( $tpa_dir, true );
				}
			}
		}
	);

	// nginx hit log (FBS-82478). It lives under uploads/xspeed/, NOT the
	// cache dir, precisely so that a pasted nginx `access_log` directive
	// pointing at it does NOT get its parent directory deleted here — if it
	// did, `nginx -t` would fail [emerg] and refuse to (re)start, taking
	// down EVERY vhost on the host until someone manually finds the orphaned
	// directive. We therefore EMPTY the log file but DELIBERATELY LEAVE THE
	// DIRECTORY in place, so any still-pasted directive keeps a valid,
	// openable target after the plugin is gone. (A stray empty dir is
	// harmless; a broken nginx is not.) Users are also warned in the admin
	// UI to remove the snippet before uninstalling.
	$hits_log = WP_CONTENT_DIR . '/uploads/xspeed/hits.log';
	if ( function_exists( 'wp_upload_dir' ) ) {
		$uploads = wp_upload_dir( null, false );
		if ( is_array( $uploads ) && empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
			$hits_log = rtrim( (string) $uploads['basedir'], '/' ) . '/xspeed/hits.log';
		}
	}
	if ( $wp_filesystem->exists( $hits_log ) ) {
		// Truncate, don't delete the dir — keep the access_log target openable.
		$wp_filesystem->put_contents( $hits_log, '', FS_CHMOD_FILE );
	}

	// Local Analytics' copies of gtag.js. Pages cached with them are gone
	// with the cache dir above, so nothing points at these files any more.
	$analytics_dir = WP_CONTENT_DIR . '/uploads/xspeed-analytics';
	if ( function_exists( 'wp_upload_dir' ) ) {
		$uploads = wp_upload_dir( null, false );
		if ( is_array( $uploads ) && empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
			$analytics_dir = rtrim( (string) $uploads['basedir'], '/' ) . '/xspeed-analytics';
		}
	}
	if ( $wp_filesystem->is_dir( $analytics_dir ) ) {
		$wp_filesystem->delete( $analytics_dir, true );
	}

	// Static-cache tree — separate from the flat-hash cache dir, holds
	// the {host}/{path}/index.html files the .htaccess rewrite block
	// serves directly. Same teardown rules as XSPEED_CACHE_DIR.
	$static_dir = WP_CONTENT_DIR . '/cache/xspeed-static';
	if ( $wp_filesystem->is_dir( $static_dir ) ) {
		$wp_filesystem->delete( $static_dir, true );
	}

	// Rewrite block in site-root .htaccess. WP's marker helpers handle
	// the "remove only our block" semantics — passing an empty array
	// strips the markers in place.
	$htaccess = ABSPATH . '.htaccess';
	if ( $wp_filesystem->exists( $htaccess ) && $wp_filesystem->is_writable( $htaccess ) ) {
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		insert_with_markers( $htaccess, 'xSpeed Static Cache', array() );
	}

	// Serialize the shared drop-in/config teardown with Cache::toggle(). If
	// the lock is unavailable, leave shared state and its receipt untouched.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- flock requires a local handle; failure is fail-closed.
	$ownership_lock = @fopen( WP_CONTENT_DIR . '/.xspeed-page-cache.lock', 'c+' );
	if ( ! is_resource( $ownership_lock ) || ! flock( $ownership_lock, LOCK_EX ) ) {
		return;
	}

	require_once __DIR__ . '/includes/wp-cache-constant.php';
	$drop_in     = WP_CONTENT_DIR . '/advanced-cache.php';
	$dropin_ours = false;
	if ( $wp_filesystem->exists( $drop_in ) ) {
		$contents    = $wp_filesystem->get_contents( $drop_in );
		$dropin_ours = is_string( $contents ) && xspeed_has_canonical_dropin_signature( $contents );
		if ( $dropin_ours ) {
			$wp_filesystem->delete( $drop_in );
		}
	}

	$wp_config = file_exists( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( ABSPATH ) . '/wp-config.php';
	// `defined()` alone, not `&& WP_CACHE`: the old truthiness test skipped
	// the removal whenever the constant was false/0 — exactly the orphan we
	// are here to clean up — while still entering it for TRUE/1, where the
	// hardcoded-lowercase regex then matched nothing and reported success.
	// Strip whatever spelling is there. (#9)
	//
	// Gated on the drop-in being ours: if another caching plugin holds
	// advanced-cache.php, WP_CACHE is the switch that loads THEIR file, and
	// stripping it on our way out would silently disable their page cache.
	if ( $wp_filesystem->is_writable( $wp_config ) ) {
		$config = $wp_filesystem->get_contents( $wp_config );
		if ( is_string( $config ) ) {
			// Same helper Cache::set_wp_cache_constant() uses — one pattern,
			// one place. uninstall.php loads no plugin classes, hence a
			// plain requirable function rather than a method.
			require_once __DIR__ . '/includes/wp-cache-constant.php';
			$receipt = get_option( 'xspeed_page_cache_ownership_receipt', '' );
			$marked  = xspeed_wp_cache_receipt_matches( $config, $receipt );
			/*
			 * A receipt proves WE wrote the line; it does not prove the line
			 * is still ours to remove. If a competitor has since taken over
			 * advanced-cache.php, WP_CACHE is what loads THEIR drop-in — they
			 * had no reason to touch an already-true define, so our receipt
			 * comment is still sitting beside it. Stripping on the receipt
			 * alone silently stopped their live page cache.
			 *
			 * A foreign drop-in therefore vetoes the removal outright, which
			 * is the same rule Cache::set_wp_cache_constant() applies in the
			 * running plugin; only this path was missing it. `$dropin_ours`
			 * covers the file we just deleted, `$marked` the case where there
			 * is no drop-in left at all.
			 */
			$foreign_dropin = $wp_filesystem->exists( $drop_in ) && ! $dropin_ours;
			if ( ! $foreign_dropin && ( $dropin_ours || $marked ) ) {
				$config = xspeed_strip_wp_cache_define( $config );
				$wp_filesystem->put_contents( $wp_config, $config, FS_CHMOD_FILE );
			}
		}
	}
	// Each site that switched the page cache on wrote its own receipt.
	$xspeed_each_site(
		static function (): void {
			delete_option( 'xspeed_page_cache_ownership_receipt' );
		}
	);
	flock( $ownership_lock, LOCK_UN );
	fclose( $ownership_lock );
	// Our own lock file, left in wp-content after everything else of ours is
	// gone. Deleted last, after the handle is closed, so we are not
	// unlinking a lock we are still inside. That ordering is hygiene, not a
	// guarantee: a request already past the fopen would hold a handle to an
	// unlinked inode. Harmless here — by this point the plugin is being
	// removed and nothing will take the lock again.
	$wp_filesystem->delete( WP_CONTENT_DIR . '/.xspeed-page-cache.lock' );
}

/**
 * One site's settings-side rows, cron events and score table.
 *
 * Runs once per site of a network, after switch_to_blog(), so every
 * name, `$wpdb->options` and `$wpdb->prefix` here are the current site's.
 */
function xspeed_uninstall_site_rows() {
	global $wpdb;
	// Durable_Memo entries (Durable_Memo::NAMES); the class is not loaded
	// here. Every site's admin can fill them.
	foreach ( array( 'object_dropin_owner', 'gzip_active', 'browser_cache_probe' ) as $memo ) {
		delete_option( 'xspeed_memo_' . $memo );
	}
	delete_option( 'xspeed_server_type' );
	delete_option( 'xspeed_oc_dropin_synced' );
	delete_option( 'xspeed_oc_generation' );
	delete_option( 'xspeed_oc_sync_attempts' );
	delete_option( 'xspeed_oc_sync_target' );
	delete_option( 'xspeed_oc_sync_last_attempt' );
	delete_option( 'xspeed_oc_sync_last_error' );
	delete_option( 'xspeed_oc_flush_log' );
	delete_option( 'xspeed_oc_eviction_readings' );
	delete_option( 'xspeed_oc_namespace_cleanup' );
	delete_option( 'xspeed_oc_namespace_cleanup_attempts' );
	delete_option( 'xspeed_oc_cleanup_queued_1_4_5' );
	delete_option( 'xspeed_oc_reclaim_queued_1_4_6' );
	delete_option( 'xspeed_oc_reclaim' );
	delete_option( 'xspeed_oc_generation_drain' );
	delete_option( 'xspeed_oc_installed' );
	delete_option( 'xspeed_oc_write_refused' );
	delete_option( 'xspeed_oc_written_lines' );
	delete_option( 'xspeed_oc_host_lines' );
	delete_option( 'xspeed_oc_extensions' );
	delete_option( 'xspeed_oc_extension_failure' );
	delete_option( 'xspeed_oc_extension_expires' );
	delete_option( 'xspeed_oc_config_written' );
	wp_unschedule_hook( 'xspeed_oc_reclaim' );
	wp_unschedule_hook( 'xspeed_oc_generation_drain' );
	wp_unschedule_hook( 'xspeed_oc_extension_expiry' );
	delete_option( 'xspeed_last_mobile_separate' );
	delete_option( 'xspeed_home_cache_verdict' );
	delete_option( 'xspeed_last_tablet_split' );
	delete_option( 'xspeed_last_edge_device_keyed' );
	delete_option( 'xspeed_rules_inputs' );
	delete_option( 'xspeed_redirect_to_onboarding' );
	delete_option( 'xspeed_preloader_firewall_block' );
	delete_option( 'xspeed_preloader_state' );
	delete_option( 'xspeed_onboarding_complete' );
	// Provenance a host plugin wrote before it activated us, and the profile
	// that install came up with.
	delete_option( 'xspeed_installed_by' );
	delete_option( 'xspeed_installer' );
	delete_option( 'xspeed_install_profile' );
	// Written by the copy-vendored Setup that host plugins used to carry
	// before xSpeed seeded its own conflict-safe profile on activation. We no
	// longer write it; an older host may have, and it is ours to clean up.
	delete_option( 'xspeed_setup_snapshot' );
	// Where the scheduled database clean stopped. Kept here, above the
	// filesystem early returns below, so a site whose filesystem cannot be
	// reached still loses it.
	delete_option( 'xspeed_db_clean_cursor' );
	delete_option( 'xspeed_gc_cursor' );
	delete_option( 'xspeed_gc_static_cursor' );
	wp_clear_scheduled_hook( 'xspeed_gc' );
	wp_clear_scheduled_hook( 'xspeed_gc_static' );
	delete_option( 'xspeed_cache_off_notice_dismissed' );
	// Device_Check's notes of pages that ask for the device, and their check.
	delete_option( 'xspeed_device_pages' );
	wp_clear_scheduled_hook( 'xspeed_device_check_pages' );


	// Hit counters — ours, and simply never named here before.
	// xspeed_hit_buffer is BOTH an option and a transient of the same name
	// (Hit_Counter uses one string for the memory buffer and the durable
	// counter), so both stores need clearing.
	delete_option( 'xspeed_hit_buffer' );
	delete_transient( 'xspeed_hit_buffer' );
	delete_option( 'xspeed_hit_daily' );
	// A finished scan's id waiting to be sent to the Hub, and its event.
	delete_option( 'xspeed_hub_scan_notice' );
	wp_clear_scheduled_hook( 'xspeed_hub_scan_notice' );
	wp_clear_scheduled_hook( 'xspeed_local_analytics_fetch' );
	delete_option( 'xspeed_local_analytics' );

	// Usage-tracking state, which lives in the shared WP Insights rows rather
	// than under our own prefix. Left behind, the consent key survives an
	// uninstall: a REINSTALL then reads as already opted in before the wizard
	// has asked anything, and a later deactivation posts a diagnostic payload
	// for a consent this install never collected (#439).
	//
	// The two keyed rows are SHARED with sibling WPDeveloper plugins, so only
	// our own key comes out and the row itself is deleted only once nothing
	// else is using it. Deleting them outright would wipe another plugin's
	// consent state.
	foreach ( array( 'wpins_allow_tracking', 'wpins_last_track_time' ) as $shared ) {
		$value = get_option( $shared );
		if ( ! is_array( $value ) ) {
			continue; // Absent, or a shape we did not write — leave it alone.
		}
		unset( $value['xspeed'] );
		if ( empty( $value ) ) {
			delete_option( $shared );
		} else {
			update_option( $shared, $value );
		}
	}
	// The deactivation-feedback payload. Normally consumed-then-deleted by the
	// tracker's own deactivation send, but that only happens when consent
	// passes and the send succeeds — a user who deactivates without consent
	// leaves both rows behind, and they are exactly the orphaned diagnostic
	// payload #439 describes.
	delete_option( 'wpins_deactivation_reason_xspeed' );
	delete_option( 'wpins_deactivation_details_xspeed' );
	// The tracker's recurring send. Cleared on opt-out, but nothing guarantees
	// an opt-out ever happened before the uninstall.
	wp_clear_scheduled_hook( 'xspeed_do_weekly_action' );
	// Health's edge-mode probe: its pending run and its stored verdict.
	wp_clear_scheduled_hook( 'xspeed_edge_mode_probe_refresh' );
	delete_transient( 'xspeed_edge_mode_probe' );
	delete_transient( 'xspeed_edge_mode_probe_token' );
	// The CSS & JavaScript panel's list of pages async CSS left blocking.
	delete_transient( 'xspeed_async_css_skips' );
	// Our own WP Insights rows: the site id, the original URL, and the last
	// payload — whose name embeds the site id. The payload names are
	// derivable from the id, but a failed earlier uninstall or a renamed row
	// shape would strand them, so sweep the prefix. `xspeed-pro`'s rows
	// survive this only because its slug's HYPHEN doesn't match the
	// underscore in `wpins_xspeed_%` — that separator is load-bearing.
	delete_option( 'wpins_xspeed_site_id' );
	delete_option( 'wpins_xspeed_original_url' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- options API has no prefix delete; uninstall only.
	$wpins_rows = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'wpins_xspeed_' ) . '%'
		)
	);
	foreach ( (array) $wpins_rows as $wpins_row ) {
		delete_option( $wpins_row );
	}

	// Licence command rows (#954): the per-licence recheck slot and the
	// claimed one-time grants. Plain options named by an id or a hash, so
	// only a prefix sweep finds them.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- options API has no prefix delete; uninstall only.
	$licence_rows = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'xspeed_licence_recheck_' ) . '%',
			$wpdb->esc_like( 'xspeed_pgrant_' ) . '%'
		)
	);
	foreach ( (array) $licence_rows as $licence_row ) {
		delete_option( $licence_row );
	}

	// Per-URL write-hold records. One transient per held URL, named by a
	// hash, so only a prefix sweep finds them. The values expire on their own;
	// this removes the rows.
	delete_transient( 'xspeed_write_hold_logged' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- options API has no prefix delete; uninstall only.
	$write_hold_rows = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_xspeed_write_hold_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_xspeed_write_hold_' ) . '%'
		)
	);
	foreach ( (array) $write_hold_rows as $write_hold_row ) {
		delete_option( $write_hold_row );
	}

	// Score history — the plugin's own table, plus the legacy option the
	// table was migrated from (kept on upgrade so a bad migration is
	// recoverable; there is nothing to recover on uninstall).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, uninstall.
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'xspeed_scores' );
	delete_option( 'xspeed_score_schema' );
	delete_option( 'xspeed_score_history' );
}

/**
 * One site's rows that no other uninstall step named (#458).
 *
 * The MCP OAuth store comes first: it holds every connected client's secret,
 * its authorization codes and its access and refresh tokens, and it outlived
 * the plugin. The cron events were cleared only on deactivation, which an
 * uninstall does not always follow. The rest are caches, probe results and
 * state that a reinstall would otherwise read back as current.
 *
 * Runs once per site of a network, after switch_to_blog(), so every name
 * and `$wpdb->options` here are the current site's. Only names this plugin
 * writes are deleted; an add-on keeps its own rows under the same `xspeed_`
 * prefix, so there is no blanket prefix sweep.
 */
function xspeed_uninstall_leftover_rows() {
	foreach (
		array(
			'xspeed_mcp_oauth',
			'xspeed_mcp_activity',
			'xspeed_mcp_approvals',
			// The site-wide Hub record from before links were kept per admin.
			'xspeed_module_mcp_hub',
			'xspeed_scan_result',
			'xspeed_scan_pending',
			'xspeed_score_pending',
			'xspeed_benchmark_history',
			'xspeed_access_log_offset',
			'xspeed_access_log_matched_at',
			'xspeed_apache_mod_headers',
			'xspeed_migration_imported',
			'xspeed_migration_source_active',
			'xspeed_cloudflare_health',
			'xspeed_oc_write_probe',
			'xspeed_autoload_rows',
			'xspeed_turbo_default_purged_1_4_9',
		) as $option
	) {
		delete_option( $option );
	}

	foreach (
		array(
			'xspeed_cookie_probe',
			'xspeed_cache_inventory',
			'xspeed_preloader_state',
			'xspeed_static_skip',
			'xspeed_browser_cache_probe',
			'xspeed_gzip_active',
			'xspeed_brotli_probe',
			'xspeed_brotli_probe_inflight',
			'xspeed_img_dims',
			'xspeed_list_block_pages',
			'xspeed_mobile_equality_probe',
			'xspeed_rewrite_probe',
			'xspeed_dropin_stale',
			'xspeed_object_dropin_owner',
			'xspeed_optimize_measured_at',
			'xspeed_hub_resync_sent',
			'xspeed_hub_reconcile',
			'xspeed_spare_lock_logged',
		) as $transient
	) {
		delete_transient( $transient );
	}

	// wp_unschedule_hook(), not wp_clear_scheduled_hook(): the Cloudflare
	// purge events carry arguments, and only the former clears every copy.
	foreach (
		array(
			'xspeed_preloader_tick',
			'xspeed_preloader_recurring',
			'xspeed_database_cleanup',
			'xspeed_cookie_probe_refresh',
			'xspeed_cloudflare_purge_urls',
			'xspeed_cloudflare_purge_edge_all',
			'xspeed_oc_switch_warm',
		) as $hook
	) {
		wp_unschedule_hook( $hook );
	}

	// Rows named by a token hash, a user id, an IP bucket or a post id, so
	// only a prefix finds them. Transients are swept as rows too: with no
	// persistent object cache that is where they live, and with one they
	// expire on their own.
	global $wpdb;
	if ( ! is_object( $wpdb ) ) {
		return;
	}
	$option_prefixes    = array(
		'xspeed_mcp_clean_',    // MCP confirm tokens (Mcp_Tools).
		'xspeed_mcp_approval_', // Pending MCP approvals (Mcp_Approvals).
		// Request_Token::claim_once() keeps these as plain rows, not
		// transients: a redeemed Hub connect code and a spent attach nonce.
		'xspeed_hubcc_',
		'xspeed_hubnc_',
	);
	$transient_prefixes = array(
		'xspeed_mcp_rl_',              // MCP auth lockout counters.
		'xspeed_mcp_reg_',             // OAuth client registration rate limit.
		'xspeed_mcp_approval_result_', // Approval outcomes waiting to be read.
		'xspeed_purge_result_',        // Per-user purge notices.
		'xspeed_dprobe_',              // Device check probe tokens.
		'xspeed_hubc_',                // Hub connect handshakes.
		'xspeed_cache_on_refused_',    // Per-user "cache refused" notices.
		'xspeed_saved_',               // Per-post save fingerprints.
		'xspeed_cf_skip_',             // Cloudflare purge skip notes.
		'xspeed_purge_kept_',          // Per-user "purge kept pages" notices.
	);
	$likes = array();
	foreach ( $option_prefixes as $prefix ) {
		$likes[] = $wpdb->esc_like( $prefix ) . '%';
	}
	foreach ( $transient_prefixes as $prefix ) {
		$likes[] = $wpdb->esc_like( '_transient_' . $prefix ) . '%';
		$likes[] = $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%';
	}
	foreach ( $likes as $like ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- options API has no prefix delete; uninstall only.
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		foreach ( (array) $rows as $row ) {
			delete_option( $row );
		}
	}
}
