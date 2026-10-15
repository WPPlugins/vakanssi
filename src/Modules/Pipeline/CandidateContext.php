<?php
/**
 * Candidate cross-application context (the "Candidate history" bridge).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reduces a candidate's full set of applications to the ones OTHER than the one
 * currently open, plus the at-a-glance flags the pipeline card + drawer show:
 * how many other applications the person has, how many are still active, and
 * whether they have applied to this same job before ("re-applicant").
 *
 * WordPress-free (pure) so it is unit-testable; the DB read, authorization
 * scoping, and stage-name resolution live in {@see CandidateContextService}.
 */
final class CandidateContext {

	/**
	 * Summarise a candidate's application set relative to the one being viewed.
	 *
	 * @param array<int, array<string, mixed>> $applications   Every application row for the candidate.
	 * @param int                              $current_app_id The application currently open (excluded from `related`).
	 * @param int                              $current_job_id The job the open application targets (drives `has_reapplied`).
	 * @return array{related: array<int, array<string, mixed>>, summary: array{count: int, total: int, jobs_count: int, active_count: int, has_reapplied: bool, first_applied: string}}
	 */
	public static function summarize( array $applications, $current_app_id, $current_job_id ) {
		$current_app_id = (int) $current_app_id;
		$current_job_id = (int) $current_job_id;

		$related       = array();
		$active_count  = 0;
		$has_reapplied = false;

		$total         = 0;
		$jobs          = array();
		$first_applied = '';

		foreach ( $applications as $app ) {
			$id = isset( $app['id'] ) ? (int) $app['id'] : 0;
			if ( $id <= 0 ) {
				continue;
			}

			// Whole-person tallies (include the current application).
			++$total;
			$job_id = isset( $app['job_id'] ) ? (int) $app['job_id'] : 0;
			if ( $job_id > 0 ) {
				$jobs[ $job_id ] = true;
			}
			$created = isset( $app['created_at'] ) ? (string) $app['created_at'] : '';
			if ( '' !== $created && ( '' === $first_applied || $created < $first_applied ) ) {
				$first_applied = $created;
			}

			// Cross-application context excludes the application being viewed.
			if ( $id === $current_app_id ) {
				continue;
			}

			$related[] = $app;

			if ( isset( $app['status'] ) && 'active' === $app['status'] ) {
				++$active_count;
			}
			if ( $current_job_id > 0 && $job_id === $current_job_id ) {
				$has_reapplied = true;
			}
		}

		return array(
			'related' => $related,
			'summary' => array(
				'count'         => count( $related ),
				'total'         => $total,
				'jobs_count'    => count( $jobs ),
				'active_count'  => $active_count,
				'has_reapplied' => $has_reapplied,
				'first_applied' => $first_applied,
			),
		);
	}
}
