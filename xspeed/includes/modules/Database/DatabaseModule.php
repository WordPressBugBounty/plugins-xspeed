<?php
/**
 * Database cleanup module — read-first scan + selective cleanup +
 * OPTIMIZE TABLE + optional auto-cleanup schedule.
 *
 * Tier: Free per FEATURES.md Database §1–11. (DB-side activity log
 * Database §12 stays Pro.)
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Database;

defined( 'ABSPATH' ) || exit;

use XSpeed\Database_Cleaner;
use XSpeed\Module;
use XSpeed\Settings_Manager;

final class DatabaseModule extends Module {

	public const SLUG    = 'database';
	public const TIER    = self::TIER_FREE;
	public const VERSION = '1.0.0';

	/**
	 * The hook name of Database_Cleaner::CRON_HOOK, spelled out here. Reading
	 * the constant there loaded that 27 KB class on every page view,
	 * which a host with a full opcache compiles each time (#1159).
	 * ModuleHookNamesTest keeps the two equal.
	 */
	public const CLEANUP_HOOK = 'xspeed_database_cleanup';

	public function ui_metadata(): array {
		return array(
			'label'        => __( 'Database', 'xspeed' ),
			'icon'         => 'Trash2',
			'description'  => __( 'Remove old revisions, spam and other leftovers, and optimize database tables.', 'xspeed' ),
			'custom_panel' => 'DatabaseCleanerPanel',
			'group'        => 'tools',
		);
	}

	public function settings_schema(): array {
		return array(
			'schedule' => array(
				'type'          => 'enum',
				'default'       => 'manual',
				'options'       => array( 'manual', 'hourly', 'daily', 'weekly' ),
				'option_labels' => array(
					'manual' => 'Manual',
					'hourly' => 'Hourly',
					'daily'  => 'Daily',
					'weekly' => 'Weekly',
				),
				'label'         => __( 'Automatic cleanup', 'xspeed' ),
				'description'   => __( 'How often xSpeed cleans the database on its own. Manual means it only cleans when you press the button.', 'xspeed' ),
			),
			'included_types' => array(
				'type'        => 'list',
				'default'     => array(),
				'item_type'   => 'string',
				'label'       => __( 'What to clean automatically', 'xspeed' ),
				'description' => __( 'The items the scheduled cleanup removes. If you leave this empty, nothing is cleaned, even with a schedule set.', 'xspeed' ),
				'dependsOn'   => array(
					'any' => array(
						array( 'field' => 'schedule', 'value' => 'hourly' ),
						array( 'field' => 'schedule', 'value' => 'daily' ),
						array( 'field' => 'schedule', 'value' => 'weekly' ),
					),
				),
			),
			'limit_revisions' => array(
				'type'        => 'bool',
				'default'     => false,
				'label'       => __( 'Limit post revisions', 'xspeed' ),
				'description' => __( 'Cap how many revisions WordPress keeps for each post. Cleanup removes revisions that already exist; this stops them piling up again.', 'xspeed' ),
			),
			'revisions_to_keep' => array(
				'type'        => 'int',
				'default'     => 5,
				'min'         => 0,
				'max'         => 500,
				'label'       => __( 'Revisions to keep', 'xspeed' ),
				'description' => __( '0 turns revisions off completely. Older revisions are trimmed the next time each post is saved; to remove the backlog now, clean Post Revisions above.', 'xspeed' ),
				'dependsOn'   => array( 'field' => 'limit_revisions' ),
			),
		);
	}

	/**
	 * WP_POST_REVISIONS as wp-config.php (or an earlier plugin) set it, or
	 * null when nobody did. Read in boot(), on plugins_loaded: after that,
	 * core defines it as `true` itself, so defined() stops telling the two
	 * cases apart.
	 *
	 * Not the schema's `constants` pinning (#398): that tests defined() at
	 * request time, when core's own default makes it always true.
	 *
	 * @var bool|int|null
	 */
	private static $configured_revisions = null;

	/**
	 * @param int      $num  Revisions WordPress would keep; -1 means all.
	 * @param \WP_Post $post
	 * @return int
	 */
	public static function filter_revisions_to_keep( $num, $post ) {
		// A wp-config.php value is the site owner's decision; leave it alone.
		if ( null !== self::$configured_revisions ) {
			return $num;
		}
		// Core already answered 0 for post types without revision support.
		if ( ! $post instanceof \WP_Post || ! post_type_supports( $post->post_type, 'revisions' ) ) {
			return $num;
		}
		$opts = Settings_Manager::get( self::SLUG );
		if ( empty( $opts['limit_revisions'] ) ) {
			return $num;
		}
		return max( 0, (int) ( $opts['revisions_to_keep'] ?? 5 ) );
	}

	public function ui_notices(): array {
		if ( null === self::$configured_revisions ) {
			return array();
		}
		$value = self::$configured_revisions;
		if ( true === $value ) {
			$shown = 'true';
		} elseif ( false === $value ) {
			$shown = 'false';
		} else {
			$shown = (string) (int) $value;
		}
		return array(
			array(
				'tone'  => 'info',
				'title' => __( 'The revision limit is set outside xSpeed', 'xspeed' ),
				'body'  => sprintf(
					/* translators: %s: value of WP_POST_REVISIONS, e.g. 5 or false. */
					__( 'WP_POST_REVISIONS is set to %s, usually in wp-config.php, so Limit Post Revisions below has no effect. Remove that definition to manage the limit here.', 'xspeed' ),
					$shown
				),
			),
		);
	}

	public function rest_routes(): array {
		// Schema POST/GET come from the base; we add three custom routes.
		$default = parent::rest_routes();
		return array_merge(
			$default,
			array(
				array(
					'path'     => '/scan',
					'methods'  => 'GET',
					'callback' => array( $this, 'rest_scan' ),
				),
				array(
					'path'     => '/clean',
					'methods'  => 'POST',
					'callback' => array( $this, 'rest_clean' ),
				),
				array(
					'path'     => '/optimize',
					'methods'  => 'POST',
					'callback' => array( $this, 'rest_optimize' ),
				),
			)
		);
	}

	public function cli_commands(): array {
		return array(
			array(
				'name'      => 'xspeed db',
				'risk'      => array( 'scan' => 'read', 'clean' => 'destructive', 'optimize' => 'write' ),
				// From a network's main site `optimize` reaches every table of
				// the network (#1057).
				'capabilities' => array( self::class, 'cli_capabilities' ),
				'callback'  => array( $this, 'cli_handler' ),
				'shortdesc' => 'Scan or clean WordPress bloat. Use --types=a,b to clean specific categories.',
				'ai_hint'   => 'Find and remove database bloat (post revisions, spam comments, expired transients, orphaned metadata). Always `scan` first to see what would go; `clean` is destructive and requires confirmation.',
				'synopsis'  => array(
					array(
						'type'     => 'positional',
						'name'     => 'action',
						'options'  => array( 'scan', 'clean', 'optimize' ),
						'optional' => false,
					),
					array(
						'type'     => 'assoc',
						'name'     => 'types',
						'optional' => true,
					),
				),
			),
		);
	}

	/**
	 * What an MCP `db` call needs on multisite from the person it acts for.
	 * `optimize` runs OPTIMIZE TABLE on every table that starts with this
	 * site's prefix, and the main site's prefix is the start of every other
	 * site's tables and the network's own, so there it needs a network
	 * administrator. Another site's prefix covers only its own tables.
	 *
	 * @param string               $action     The action.
	 * @param array<int, string>   $positional Positionals after it.
	 * @param array<string, mixed> $options    Named options.
	 * @return string[]
	 */
	public static function cli_capabilities( string $action, array $positional = array(), array $options = array() ): array {
		unset( $positional, $options );
		if ( 'optimize' !== $action || ! is_multisite() || ! is_main_site() ) {
			return array();
		}
		return \XSpeed\Modules\Mcp\Mcp_Principal::network_capabilities();
	}

	public function boot(): void {
		self::$configured_revisions = defined( 'WP_POST_REVISIONS' ) ? constant( 'WP_POST_REVISIONS' ) : null;
		add_filter( 'wp_revisions_to_keep', array( __CLASS__, 'filter_revisions_to_keep' ), 10, 2 );
		add_action( self::CLEANUP_HOOK, array( Database_Cleaner::class, 'cron_tick' ) );
		add_action( 'update_option_xspeed_module_database', array( $this, 'on_settings_change' ), 10, 2 );
		add_action( 'add_option_xspeed_module_database', array( $this, 'on_settings_added' ), 10, 2 );
	}

	public function deactivate(): void {
		wp_clear_scheduled_hook( Database_Cleaner::CRON_HOOK );
	}

	/**
	 * The schedule or the selected types changed: reschedule, and drop the
	 * scheduled clean's resume point. A cursor left in place would carry on
	 * deleting a category the user has just switched off. Any other save
	 * returns early and keeps both. clean() also discards a cursor written for
	 * a different selection, so this is the belt to that brace.
	 */
	public function on_settings_change( $old, $new ): void {
		// A revision-limit save must not reschedule cleanup: apply_schedule()
		// restarts the timer, which pulled a weekly run forward on every save.
		$old = is_array( $old ) ? $old : array();
		if ( is_array( $new )
			&& ( $old['schedule'] ?? null ) === ( $new['schedule'] ?? null )
			&& ( $old['included_types'] ?? null ) === ( $new['included_types'] ?? null ) ) {
			return;
		}
		$schedule = is_array( $new ) ? (string) ( $new['schedule'] ?? 'manual' ) : 'manual';
		$types    = is_array( $new ) && isset( $new['included_types'] ) && is_array( $new['included_types'] ) ? $new['included_types'] : array();
		Database_Cleaner::reset_cursor();
		Database_Cleaner::apply_schedule( $schedule, $types );
	}

	public function on_settings_added( $name, $value ): void {
		$schedule = is_array( $value ) ? (string) ( $value['schedule'] ?? 'manual' ) : 'manual';
		$types    = is_array( $value ) && isset( $value['included_types'] ) && is_array( $value['included_types'] ) ? $value['included_types'] : array();
		Database_Cleaner::reset_cursor();
		Database_Cleaner::apply_schedule( $schedule, $types );
	}

	public function rest_scan( \WP_REST_Request $request ) {
		return rest_ensure_response(
			array(
				'scan'   => Database_Cleaner::scan(),
				'labels' => Database_Cleaner::type_labels(),
			)
		);
	}

	public function rest_clean( \WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}
		$types = isset( $params['types'] ) && is_array( $params['types'] ) ? $params['types'] : array();
		if ( empty( $types ) ) {
			return new \WP_Error( 'xspeed_db_no_types', __( 'Provide at least one cleanup type.', 'xspeed' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( Database_Cleaner::clean( $types ) );
	}

	public function rest_optimize( \WP_REST_Request $request ) {
		return rest_ensure_response(
			array(
				'optimized' => Database_Cleaner::optimize_tables(),
			)
		);
	}

	public function cli_handler( array $args, array $assoc ): void {
		$action = $args[0] ?? 'scan';

		switch ( $action ) {
			case 'scan':
				foreach ( Database_Cleaner::scan() as $key => $row ) {
					\WP_CLI::log( sprintf( '%-26s %s — %d rows', $key, $row['label'], $row['count'] ) );
				}
				return;

			case 'clean':
				$types = isset( $assoc['types'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $assoc['types'] ) ) ) : array_keys( Database_Cleaner::type_labels() );
				$res   = Database_Cleaner::clean( $types );
				foreach ( $res['skipped'] as $key ) {
					\WP_CLI::warning( sprintf( 'Unknown type "%s" skipped. Run `wp xspeed db scan` for the list.', $key ) );
				}
				foreach ( $res['remaining'] as $key => $left ) {
					\WP_CLI::log( sprintf( '%-26s %d removed, %d left', $key, (int) ( $res['cleaned'][ $key ] ?? 0 ), $left ) );
				}
				$left = array_sum( $res['remaining'] );
				if ( $res['partial'] && $left > 0 ) {
					// Each run is time-boxed so a large trash can't outlive the
					// request. Nothing carries over: the next run starts over
					// on whatever still matches.
					\WP_CLI::warning( sprintf( 'Stopped at the time limit. %d left — run it again to continue.', $left ) );
					return;
				}
				\WP_CLI::success( 'Cleanup complete.' );
				return;

			case 'optimize':
				$res = Database_Cleaner::optimize_tables();
				foreach ( $res as $table => $ok ) {
					\WP_CLI::log( sprintf( '%-40s %s', $table, $ok ? 'ok' : 'failed' ) );
				}
				\WP_CLI::success( 'Tables optimized.' );
				return;

			default:
				\WP_CLI::error( "Unknown action: $action" );
		}
	}
}
