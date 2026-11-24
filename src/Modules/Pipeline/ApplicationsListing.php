<?php
/**
 * One page of the pipeline board's applications.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The query behind GET /vakanssi/v1/applications, taking plain arguments so
 * every reader of the board's list runs the same statements as the REST route
 * instead of a copy that could drift from it.
 *
 * It reads no request and checks no capability: the caller authorizes first.
 * The collection scope it applies is the current user's, exactly as the REST
 * route's is.
 */
final class ApplicationsListing {

	/**
	 * One page of the board's applications under the given job, stage and
	 * search, and how many match in all.
	 *
	 * Same search semantics as the list and export (full name in either order
	 * included), so the board and the List view never disagree about what a
	 * search finds: the filter predicates are the ones {@see ApplicationsQuery}
	 * documents, each always present and switched off by its own value. The
	 * board has no person filter, so `candidate` is always 0.
	 *
	 * @param array<string, mixed> $filters  Keys: job (int), stage (int), search (string). A missing key is no filter.
	 * @param int                  $per_page Rows per page.
	 * @param int                  $offset   Rows to skip.
	 * @return array{0: int, 1: array<int, array<string, mixed>>}
	 */
	public function page( array $filters, $per_page, $offset ) {
		global $wpdb;

		$apps       = vakanssi_table( 'applications' );
		$candidates = vakanssi_table( 'candidates' );
		$files      = vakanssi_table( 'files' );
		$meta       = vakanssi_table( 'application_meta' );
		$key        = ViewTracker::META_KEY;

		$f = ApplicationsQuery::filters(
			array(
				'job'    => isset( $filters['job'] ) ? (int) $filters['job'] : 0,
				'stage'  => isset( $filters['stage'] ) ? (int) $filters['stage'] : 0,
				'search' => empty( $filters['search'] ) ? '' : (string) $filters['search'],
			)
		);

		// Three shapes, so each keeps the plan its clause-by-clause statement
		// had. A statement that names a.job_id or a.stage_id cannot count off
		// the candidate_id index even when those predicates fold away, and
		// with no application filter that index scan is the cheapest count
		// (EXPLAIN on a 30,000-application site: index scan before, table scan
		// with the full predicate set).
		if ( ! $f['job'] && ! $f['stage'] && '' === $f['search'] ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id', $apps, $candidates ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
		} elseif ( ! $f['job'] && ! $f['stage'] ) {
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id
					WHERE ( %s = '' OR c.email LIKE %s
						OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
						OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )",
					array( $apps, $candidates, $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'] )
				)
			);
		} else {
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id
					WHERE ( %d = 0 OR a.job_id = %d )
						AND ( %d = 0 OR a.candidate_id = %d )
						AND ( %d = 0 OR a.stage_id = %d )
						AND ( %s = '' OR c.email LIKE %s
							OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
							OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )",
					array( $apps, $candidates, $f['job'], $f['job'], $f['candidate'], $f['candidate'], $f['stage'], $f['stage'], $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'] )
				)
			);
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_files, vakanssi_application_meta, vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT a.id, a.job_id, a.job_title, a.candidate_id, a.stage_id, a.status, a.rating, a.source, a.created_at, a.updated_at, a.stage_version, a.details_version, c.details_version AS candidate_details_version, c.first_name, c.last_name, c.email, EXISTS(SELECT 1 FROM %i f WHERE f.application_id = a.id) AS has_cv, (a.status = 'active' AND a.anonymized_at IS NULL AND NOT EXISTS(SELECT 1 FROM %i m WHERE m.application_id = a.id AND m.meta_key = %s)) AS is_new, (SELECT COUNT(*) FROM %i a2 WHERE a2.candidate_id = a.candidate_id AND a.candidate_id > 0 AND a2.id <> a.id) AS related_count FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id
				WHERE ( %d = 0 OR a.job_id = %d )
					AND ( %d = 0 OR a.candidate_id = %d )
					AND ( %d = 0 OR a.stage_id = %d )
					AND ( %s = '' OR c.email LIKE %s
						OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
						OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )
				ORDER BY a.created_at DESC, a.id DESC LIMIT %d OFFSET %d",
				array( $files, $meta, $key, $apps, $apps, $candidates, $f['job'], $f['job'], $f['candidate'], $f['candidate'], $f['stage'], $f['stage'], $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'], $per_page, $offset )
			),
			ARRAY_A
		);

		return array( $total, (array) $rows );
	}
}
