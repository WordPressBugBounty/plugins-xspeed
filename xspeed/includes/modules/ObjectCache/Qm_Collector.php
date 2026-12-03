<?php
/**
 * Query Monitor collector. Loaded only when Query Monitor asks for its
 * collectors, so QM_Collector exists.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\ObjectCache;

defined( 'ABSPATH' ) || exit;

final class Qm_Collector extends \QM_Collector {

	/** @var string */
	public $id = Query_Monitor::ID;

	/** @var array<string,mixed> */
	private $report = array();

	public function name() {
		return __( 'xSpeed Object Cache', 'xspeed' );
	}

	/** Runs at shutdown, after the page has done its lookups. */
	public function process() {
		$stats = Insights::request();
		if ( null === $stats ) {
			return;
		}
		$this->report = array(
			'ratio'    => Insights::ratio( (int) $stats['hits'], (int) $stats['misses'] ),
			'sections' => Query_Monitor::sections( $stats, Insights::request_flushes() ),
		);
	}

	/** @return array<string,mixed> */
	public function report(): array {
		return $this->report;
	}
}
