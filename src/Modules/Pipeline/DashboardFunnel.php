<?php
/**
 * Dashboard funnel bar computation.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a stage-distribution snapshot into renderable funnel bars: each stage
 * gets a bar `width` (percentage of the busiest stage) and the busiest OPEN
 * stage is flagged as the `pileup` — the actionable bottleneck a recruiter
 * should clear. The entry stage (first in pipeline order) is never the pileup:
 * it is the inbox, expected to be the fullest, and is already surfaced by the
 * "Your day" unviewed list — flagging it would cry wolf on every screen.
 * Terminal stages (Hired/Rejected) are never the pileup either, even if they
 * hold more rows. Stages must arrive in pipeline order. WordPress-free so it is
 * unit-testable.
 */
final class DashboardFunnel {

	/**
	 * Smallest headcount that may be flagged as a pile-up.
	 */
	const MIN_PILEUP = 5;

	/**
	 * Annotate stage rows with `width` (int 0-100) and `pileup` (bool).
	 *
	 * @param array<int, array<string, mixed>> $stages Rows with at least `count` and `type`; `active` (optional) picks the pile-up.
	 * @return array<int, array<string, mixed>>
	 */
	public static function bars( array $stages ) {
		$max = 0;
		foreach ( $stages as $stage ) {
			$count = isset( $stage['count'] ) ? (int) $stage['count'] : 0;
			if ( $count > $max ) {
				$max = $count;
			}
		}

		// The bottleneck: the OPEN-type stage holding the most candidates,
		// excluding the entry stage (index 0 — the inbox, always expected to
		// be busy). This points recruiters at the mid-pipeline stage that is
		// actually stalling, not the front door.
		$pileup_index = -1;
		$pileup_count = 0;
		foreach ( $stages as $index => $stage ) {
			if ( 0 === $index ) {
				continue;
			}
			// Only active candidates are waiting: withdrawn or closed ones left
			// in an open stage still fill its bar but cannot make it the
			// bottleneck. `count` stands in when a caller supplies no `active`.
			$count = isset( $stage['active'] ) ? (int) $stage['active'] : ( isset( $stage['count'] ) ? (int) $stage['count'] : 0 );
			$type  = isset( $stage['type'] ) ? (string) $stage['type'] : '';
			// A floor, so "the stage holding the most" only becomes a flag when
			// there is a pile to speak of. Without it a board with four candidates
			// painted whichever stage held one of them in alarm colours.
			if ( 'open' === $type && $count >= self::MIN_PILEUP && $count > $pileup_count ) {
				$pileup_count = $count;
				$pileup_index = $index;
			}
		}

		$out = array();
		foreach ( $stages as $index => $stage ) {
			$count           = isset( $stage['count'] ) ? (int) $stage['count'] : 0;
			$stage['width']  = $max > 0 ? (int) round( $count / $max * 100 ) : 0;
			$stage['pileup'] = ( $index === $pileup_index && $pileup_count > 0 );
			$out[]           = $stage;
		}

		return $out;
	}
}
