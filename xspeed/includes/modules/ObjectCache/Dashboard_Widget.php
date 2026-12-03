<?php
/**
 * Dashboard widget: object cache status, hit ratio, keys, memory and a
 * chart of the last hours. Rendered in PHP with an inline SVG so the
 * dashboard loads no app bundle. DESIGN.md §24.61. (#981)
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\ObjectCache;

defined( 'ABSPATH' ) || exit;

use XSpeed\Object_Cache;

final class Dashboard_Widget {

	public const ID = 'xspeed_object_cache';

	/** Hours the chart covers. */
	public const HOURS = 6;

	public static function boot(): void {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
		add_action( 'wp_network_dashboard_setup', array( __CLASS__, 'register' ) );
	}

	/**
	 * Shown to admins while our drop-in is installed, unless
	 * XSPEED_OC_DISABLE_WIDGET is true or the filter says no.
	 */
	public static function enabled(): bool {
		$on = ! ( defined( 'XSPEED_OC_DISABLE_WIDGET' ) && constant( 'XSPEED_OC_DISABLE_WIDGET' ) );
		/**
		 * Filters whether the object cache dashboard widget is shown.
		 *
		 * @param bool $on False when XSPEED_OC_DISABLE_WIDGET is set.
		 */
		return (bool) apply_filters( 'xspeed_oc_dashboard_widget', $on );
	}

	public static function register(): void {
		if ( ! current_user_can( 'manage_options' ) || ! self::enabled() || ! Object_Cache::is_our_dropin_present() ) {
			return;
		}
		$brand = \XSpeed\Admin::branding();
		wp_add_dashboard_widget(
			self::ID,
			/* translators: %s: plugin brand name. */
			esc_html( sprintf( __( '%s: Object Cache', 'xspeed' ), (string) $brand['name'] ) ),
			array( __CLASS__, 'render' ),
			null,
			null,
			'normal',
			'high'
		);
	}

	public static function render(): void {
		$snap = Insights::snapshot( self::HOURS );
		$dark = 'dark' === \XSpeed\Admin::user_theme();
		echo self::html( $snap, $dark ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escapes every value it prints.
	}

	/**
	 * The widget markup. Pure apart from translation and URL helpers, so a
	 * test can render it from a fixed snapshot.
	 *
	 * @param array<string,mixed> $snap Insights::snapshot().
	 */
	public static function html( array $snap, bool $dark = false ): string {
		$summary = $snap['summary'];
		$memory  = $snap['memory'];
		$ok      = ! empty( $snap['persistent'] );

		$status_text = $ok
			? sprintf(
				/* translators: 1: backend (Redis/Memcached), 2: client name. */
				__( 'Connected to %1$s (%2$s)', 'xspeed' ),
				ucfirst( (string) $snap['backend'] ),
				(string) $snap['client']
			)
			: __( 'Not connected: pages are built without the object cache', 'xspeed' );

		$evicted     = isset( $snap['evictions']['per_hour'] ) ? $snap['evictions']['per_hour'] : null;
		$policy      = is_array( $memory ) ? (string) $memory['policy'] : '';
		// The policy tile and its note speak about settings; evictions have
		// their own tile and note.
		$policy_warn = is_array( $memory ) && 'recommended' === Insights::eviction_verdict( $memory )['status'];
		$evict_warn  = null !== $evicted && $evicted > 0;

		$tiles = array(
			array(
				__( 'Hit ratio', 'xspeed' ),
				null === $summary['ratio'] ? '–' : number_format_i18n( (float) $summary['ratio'], 1 ) . '%',
				null === $summary['ratio'] ? '' : ( $summary['ratio'] >= 80 ? 'good' : 'warn' ),
			),
			array(
				__( 'Keys', 'xspeed' ),
				is_array( $memory ) && null !== $memory['keys'] ? number_format_i18n( (int) $memory['keys'] ) : '–',
				'',
			),
			array(
				__( 'Memory', 'xspeed' ),
				is_array( $memory ) ? size_format( (int) $memory['used'], 1 ) . ( $memory['max'] > 0 ? ' / ' . size_format( (int) $memory['max'], 0 ) : '' ) : '–',
				is_array( $memory ) && null !== $memory['percent'] && $memory['percent'] >= 90 ? 'warn' : '',
			),
			array(
				__( 'Policy', 'xspeed' ),
				'' !== $policy ? $policy : '–',
				$policy_warn ? 'warn' : '',
			),
			array(
				__( 'Evicted / hour', 'xspeed' ),
				null === $evicted ? '–' : number_format_i18n( (int) $evicted ),
				null === $evicted ? '' : ( $evicted > 0 ? 'warn' : 'good' ),
			),
		);

		ob_start();
		?>
<div class="xspeed-ocw<?php echo $dark ? ' is-dark' : ''; ?>">
	<style>
	.xspeed-ocw{--paper:#FFFFFF;--panel:#F5F6F8;--line:#E6E8EC;--text:#0E0F13;--muted:#686D7C;--primary:#2AA7A0;--good:#047857;--good-dot:#10B981;--warn:#92400E;--warn-dot:#F59E0B;--warn-bg:#FFFBEB;--warn-line:#FDE68A;background:var(--paper);color:var(--text);margin:-11px -12px -12px;padding:12px;font-size:13px;line-height:1.5}
	.xspeed-ocw.is-dark{--paper:#16181D;--panel:#1B1E24;--line:#282C34;--text:#E7E9EE;--muted:#868D9B;--primary:#34C0B7;--good:#6EE7B7;--good-dot:#10B981;--warn:#FDE68A;--warn-dot:#F59E0B;--warn-bg:rgba(69,26,3,.4);--warn-line:rgba(120,53,15,.6)}
	.xspeed-ocw__status{display:flex;align-items:center;gap:8px;font-weight:500}
	.xspeed-ocw__dot{width:8px;height:8px;border-radius:9999px;background:var(--good-dot);flex:none}
	.xspeed-ocw__dot.is-warn{background:var(--warn-dot)}
	.xspeed-ocw__tiles{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;margin:12px 0}
	@media (min-width:480px){.xspeed-ocw__tiles{grid-template-columns:repeat(5,minmax(0,1fr))}}
	.xspeed-ocw__tile{border:1px solid var(--line);border-radius:6px;padding:8px;min-width:0;background:var(--paper)}
	.xspeed-ocw__label{font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);font-weight:500}
	.xspeed-ocw__value{font-size:15px;font-weight:600;overflow-wrap:anywhere}
	.xspeed-ocw__value.is-good{color:var(--good)}
	.xspeed-ocw__value.is-warn{color:var(--warn)}
	.xspeed-ocw__chart{border:1px solid var(--line);border-radius:6px;padding:8px;background:var(--panel)}
	.xspeed-ocw__chart svg{display:block;width:100%;height:80px}
	.xspeed-ocw__empty{height:80px;display:flex;align-items:center;justify-content:center;text-align:center;color:var(--muted);font-size:12px}
	.xspeed-ocw__foot{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;margin-top:8px;font-size:12px;color:var(--muted)}
	.xspeed-ocw__foot a{color:var(--primary)}
	.xspeed-ocw__note{margin-top:8px;padding:6px 8px;border:1px solid var(--warn-line);background:var(--warn-bg);color:var(--warn);border-radius:6px;font-size:12px}
	</style>
	<div class="xspeed-ocw__status">
		<span class="xspeed-ocw__dot<?php echo $ok ? '' : ' is-warn'; ?>" aria-hidden="true"></span>
		<span><?php echo esc_html( $status_text ); ?></span>
	</div>
	<div class="xspeed-ocw__tiles">
		<?php foreach ( $tiles as $tile ) : ?>
			<div class="xspeed-ocw__tile">
				<div class="xspeed-ocw__label"><?php echo esc_html( $tile[0] ); ?></div>
				<div class="xspeed-ocw__value<?php echo '' !== $tile[2] ? ' is-' . esc_attr( $tile[2] ) : ''; ?>"><?php echo esc_html( $tile[1] ); ?></div>
			</div>
		<?php endforeach; ?>
	</div>
	<div class="xspeed-ocw__chart">
		<div class="xspeed-ocw__label">
			<?php
			/* translators: %d: number of hours. */
			echo esc_html( sprintf( __( 'Hit ratio, last %d hours', 'xspeed' ), (int) $snap['hours'] ) );
			?>
		</div>
		<?php echo self::chart( (array) ( $snap['chart'] ?? $snap['series'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chart() builds the SVG from numbers and escaped titles. ?>
	</div>
	<?php if ( $policy_warn ) : ?>
		<div class="xspeed-ocw__note"><?php esc_html_e( 'Redis memory settings can stop the cache from storing new values. Tools → Site Health has the details.', 'xspeed' ); ?></div>
	<?php elseif ( $evict_warn ) : ?>
		<div class="xspeed-ocw__note"><?php esc_html_e( 'Redis is full and drops cached values before they expire. Raise maxmemory. Tools → Site Health has the details.', 'xspeed' ); ?></div>
	<?php endif; ?>
	<div class="xspeed-ocw__foot">
		<span>
			<?php
			if ( $summary['samples'] > 0 ) {
				echo esc_html(
					sprintf(
						/* translators: 1: sampled requests, 2: milliseconds per request, 3: Redis commands per request, 4: Redis round trips per request. */
						__( '%1$s sampled requests · per request %2$s ms in Redis, %3$s commands in %4$s round trips', 'xspeed' ),
						number_format_i18n( (int) $summary['samples'] ),
						number_format_i18n( (float) $summary['ms_per_request'], 2 ),
						number_format_i18n( (float) $summary['commands_per_request'], 1 ),
						number_format_i18n( (float) $summary['calls_per_request'], 1 )
					)
				);
			}
			?>
		</span>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=xspeed#/cache/object-cache' ) ); ?>"><?php esc_html_e( 'Object Cache settings', 'xspeed' ); ?></a>
	</div>
</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Inline SVG line of the hit ratio per bucket, with a band for the
	 * healthy zone (80% and above), as the §24.13 trend chart does.
	 *
	 * @param array<int,array<string,int>> $series
	 */
	public static function chart( array $series ): string {
		$points = array();
		$n      = count( $series );
		foreach ( $series as $i => $row ) {
			$ratio = Insights::ratio( (int) $row['hits'], (int) $row['misses'] );
			if ( null === $ratio ) {
				continue;
			}
			$points[] = array( $i, $ratio, (int) $row['t'], (int) $row['req'] );
		}
		if ( count( $points ) < 2 ) {
			return '<div class="xspeed-ocw__empty">' . esc_html__( 'The chart fills in as visitors load pages. About 1 in 50 requests is sampled.', 'xspeed' ) . '</div>';
		}
		$w   = 280;
		$h   = 80;
		$pad = 4;
		// The axis starts at 60% or 10 points under the lowest value, so a
		// healthy line is not squashed against the top edge.
		$low = (float) min( 60, max( 0, floor( min( array_column( $points, 1 ) ) / 10 ) * 10 - 10 ) );
		$x   = static fn( $i ) => $pad + ( $n > 1 ? $i * ( $w - 2 * $pad ) / ( $n - 1 ) : 0 );
		$y   = static fn( $r ) => $pad + ( 100 - $r ) * ( $h - 2 * $pad ) / ( 100 - $low );

		$line = array();
		$dots = '';
		foreach ( $points as $p ) {
			$px     = round( $x( $p[0] ), 1 );
			$py     = round( $y( $p[1] ), 1 );
			$line[] = $px . ',' . $py;
			$title  = sprintf(
				/* translators: 1: time, 2: hit ratio, 3: sampled requests. */
				__( '%1$s: %2$s%% hit ratio, %3$s samples', 'xspeed' ),
				wp_date( 'H:i', $p[2] ),
				number_format_i18n( $p[1], 1 ),
				number_format_i18n( $p[3] )
			);
			$dots  .= sprintf( '<circle cx="%s" cy="%s" r="2" fill="var(--primary)"><title>%s</title></circle>', $px, $py, esc_html( $title ) );
		}
		$band_y = round( $y( 100 ), 1 );
		$band_h = round( $y( 80 ) - $y( 100 ), 1 );
		return sprintf(
			'<svg viewBox="0 0 %1$d %2$d" preserveAspectRatio="none" role="img" aria-label="%3$s">'
			. '<rect x="0" y="%4$s" width="%1$d" height="%5$s" fill="var(--good-dot)" fill-opacity="0.1"/>'
			. '<line x1="0" x2="%1$d" y1="%6$s" y2="%6$s" stroke="var(--good-dot)" stroke-opacity="0.4" stroke-dasharray="3 3"/>'
			. '<polyline points="%7$s" fill="none" stroke="var(--primary)" stroke-width="2" vector-effect="non-scaling-stroke"/>%8$s</svg>',
			$w,
			$h,
			esc_attr__( 'Object cache hit ratio over time', 'xspeed' ),
			$band_y,
			$band_h,
			round( $y( 80 ), 1 ),
			esc_attr( implode( ' ', $line ) ),
			$dots
		);
	}
}
