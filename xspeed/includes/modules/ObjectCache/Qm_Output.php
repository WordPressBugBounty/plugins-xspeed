<?php
/**
 * Query Monitor HTML output for the object cache panel. Loaded only when
 * Query Monitor builds its HTML outputters.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\ObjectCache;

defined( 'ABSPATH' ) || exit;

final class Qm_Output extends \QM_Output_Html {

	/** @var Qm_Collector */
	protected $collector;

	public function __construct( \QM_Collector $collector ) {
		parent::__construct( $collector );
		add_filter( 'qm/output/menus', array( $this, 'admin_menu' ), 60 );
	}

	public function name() {
		return __( 'xSpeed Object Cache', 'xspeed' );
	}

	/**
	 * @param array<string,mixed[]> $menu
	 * @return array<string,mixed[]>
	 */
	public function admin_menu( array $menu ) {
		$report = $this->collector->report();
		$title  = null === ( $report['ratio'] ?? null )
			? $this->name()
			/* translators: 1: panel name, 2: hit ratio percent. */
			: sprintf( __( '%1$s (%2$s%%)', 'xspeed' ), $this->name(), $report['ratio'] );
		$menu[ $this->collector->id() ] = $this->menu( array( 'title' => esc_html( $title ) ) );
		return $menu;
	}

	public function output() {
		$report = $this->collector->report();
		$this->before_non_tabular_output();
		if ( empty( $report['sections'] ) ) {
			echo '<section><p>' . esc_html__( 'The xSpeed object cache drop-in is not running on this request.', 'xspeed' ) . '</p></section>';
		}
		foreach ( (array) ( $report['sections'] ?? array() ) as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			echo '<section>';
			echo '<h3>' . esc_html( (string) ( $section['title'] ?? '' ) ) . '</h3>';
			echo '<table><thead><tr>';
			foreach ( (array) ( $section['columns'] ?? array() ) as $col ) {
				echo '<th scope="col">' . esc_html( (string) $col ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			$rows = (array) ( $section['rows'] ?? array() );
			if ( ! $rows ) {
				echo '<tr><td colspan="' . esc_attr( (string) max( 1, count( (array) ( $section['columns'] ?? array() ) ) ) ) . '">' . esc_html__( 'None', 'xspeed' ) . '</td></tr>';
			}
			foreach ( $rows as $row ) {
				echo '<tr>';
				foreach ( (array) $row as $cell ) {
					echo '<td>' . esc_html( is_scalar( $cell ) ? (string) $cell : '' ) . '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table></section>';
		}
		$this->after_non_tabular_output();
	}
}
