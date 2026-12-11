<?php
/**
 * Query Monitor panel for the object cache: this request's hits, misses,
 * time in Redis and lookups per group. Registered only while Query Monitor
 * runs. Other code can add tables through `xspeed_oc_qm_sections`. (#937)
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\ObjectCache;

defined( 'ABSPATH' ) || exit;

final class Query_Monitor {

	public const ID = 'xspeed-object-cache';

	public static function boot(): void {
		/*
		 * Query Monitor reads `qm/collectors` at plugins_loaded 10, before
		 * modules boot at 20, so by now the filter has already run. Add the
		 * collector straight to its registry instead; the filter is kept for
		 * a Query Monitor that collects later.
		 *
		 * The registry is asked without autoloading: Query Monitor has loaded
		 * it by then if it is active, and asking every other plugin's
		 * autoloader for it cost each page view a few dozen lookups. (#1159)
		 */
		if ( did_action( 'plugins_loaded' ) && class_exists( '\QM_Collectors', false ) && method_exists( '\QM_Collectors', 'add' ) && class_exists( '\QM_Collector' ) ) {
			if ( null !== Insights::cache() && null === \QM_Collectors::get( self::ID ) ) {
				\QM_Collectors::add( new Qm_Collector() );
			}
		} else {
			add_filter( 'qm/collectors', array( __CLASS__, 'collectors' ), 30 );
		}
		add_filter( 'qm/outputter/html', array( __CLASS__, 'outputters' ), 90 );
	}

	/**
	 * @param array<string,mixed> $collectors
	 * @return array<string,mixed>
	 */
	public static function collectors( $collectors ) {
		if ( is_array( $collectors ) && class_exists( '\QM_Collector' ) && null !== Insights::cache() ) {
			$collectors[ self::ID ] = new Qm_Collector();
		}
		return $collectors;
	}

	/**
	 * @param array<string,mixed> $output
	 * @return array<string,mixed>
	 */
	public static function outputters( $output ) {
		if ( ! is_array( $output ) || ! class_exists( '\QM_Collectors' ) || ! class_exists( '\QM_Output_Html' ) ) {
			return $output;
		}
		$collector = \QM_Collectors::get( self::ID );
		if ( $collector instanceof Qm_Collector ) {
			$output[ self::ID ] = new Qm_Output( $collector );
		}
		return $output;
	}

	/**
	 * Build the panel's tables from request_stats(). Pure, for the tests.
	 *
	 * Each section is `title`, `columns` and `rows` (lists of scalars). An
	 * add-on can append sections, for example a per-command list.
	 *
	 * @param array<string,mixed>              $stats   request_stats().
	 * @param array<int,array<string,mixed>>   $flushes Flushes this request.
	 * @return array<int,array{title:string,columns:string[],rows:array<int,array<int,scalar>>}>
	 */
	public static function sections( array $stats, array $flushes ): array {
		$hits   = (int) $stats['hits'];
		$misses = (int) $stats['misses'];
		$ratio  = Insights::ratio( $hits, $misses );

		$groups = (array) $stats['groups'];
		uasort(
			$groups,
			static fn( $a, $b ) => ( $b['hits'] + $b['misses'] ) <=> ( $a['hits'] + $a['misses'] )
		);
		$group_rows = array();
		foreach ( $groups as $name => $g ) {
			$group_rows[] = array(
				(string) $name,
				(int) $g['hits'],
				(int) $g['misses'],
				null === Insights::ratio( (int) $g['hits'], (int) $g['misses'] ) ? '-' : Insights::ratio( (int) $g['hits'], (int) $g['misses'] ) . '%',
			);
		}

		$sections = array(
			array(
				'title'   => __( 'This request', 'xspeed' ),
				'columns' => array( __( 'Hits', 'xspeed' ), __( 'Misses', 'xspeed' ), __( 'Hit ratio', 'xspeed' ), __( 'Time in Redis', 'xspeed' ), __( 'Redis commands', 'xspeed' ), __( 'Redis round trips', 'xspeed' ) ),
				'rows'    => array(
					array(
						$hits,
						$misses,
						null === $ratio ? '-' : $ratio . '%',
						number_format( (float) $stats['time'] * 1000, 2 ) . ' ms',
						(int) ( $stats['commands'] ?? 0 ),
						(int) $stats['calls'],
					),
				),
			),
			array(
				'title'   => __( 'Lookups per group', 'xspeed' ),
				'columns' => array( __( 'Group', 'xspeed' ), __( 'Hits', 'xspeed' ), __( 'Misses', 'xspeed' ), __( 'Hit ratio', 'xspeed' ) ),
				'rows'    => $group_rows,
			),
		);

		if ( $flushes ) {
			$rows = array();
			foreach ( $flushes as $f ) {
				$rows[] = array(
					'group' === $f['scope'] ? sprintf( 'group %s', $f['group'] ) : 'full',
					$f['vetoed'] ? 'vetoed' : ( $f['ok'] ? 'ok' : 'failed' ),
					(string) $f['caller'],
					implode( ' < ', (array) $f['trace'] ),
				);
			}
			$sections[] = array(
				'title'   => __( 'Flushes in this request', 'xspeed' ),
				'columns' => array( __( 'Scope', 'xspeed' ), __( 'Result', 'xspeed' ), __( 'Caller', 'xspeed' ), __( 'Trace', 'xspeed' ) ),
				'rows'    => $rows,
			);
		}

		/**
		 * Filters the tables in the object cache Query Monitor panel. Each
		 * section is an array with `title`, `columns` (strings) and `rows`
		 * (lists of scalars, one per column). Values are escaped on output.
		 *
		 * @param array<int,array<string,mixed>> $sections Tables in display order.
		 * @param array<string,mixed>            $stats    This request's counters.
		 */
		$sections = apply_filters( 'xspeed_oc_qm_sections', $sections, $stats );
		return is_array( $sections ) ? array_values( $sections ) : array();
	}
}
