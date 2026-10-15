<?php
/**
 * Shared applications filter values.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The filters the candidate inbox, the grouped person list, the CSV export and
 * the REST board share, over `applications a LEFT JOIN candidates c`.
 *
 * Every one of those statements is written out in full where it runs, so the
 * SQL a reviewer reads is the SQL that executes. Each carries the same filter
 * predicates, every one always present and switched off by its own value:
 *
 *     ( %d = 0 OR a.job_id = %d )
 *     AND ( %d = 0 OR a.candidate_id = %d )
 *     AND ( %d = 0 OR a.stage_id = %d )
 *     AND ( %s = '' OR c.email LIKE %s
 *         OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
 *         OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s
 *             OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )
 *
 * bound, in that order, as job, job, candidate, candidate, stage, stage,
 * search, like, spaced, like, like, spaced, like, like from {@see filters()}.
 * The values are inlined into the statement by `$wpdb->prepare()`, so MySQL
 * folds every switched-off predicate away before planning: `( 0 = 0 OR
 * a.job_id = 0 )` is TRUE and disappears, `( 7 = 0 OR a.job_id = 7 )` becomes
 * `a.job_id = 7` and keeps its index (measured with EXPLAIN on a 30,000
 * application site when this shape was introduced). The search narrows by
 * the term's shape: `spaced` selects the
 * name columns for a term without a space and the two full-name
 * concatenations for a term with one, and the e-mail column is searched
 * either way. The one exception is a count with no application filter
 * (no job, stage or candidate): naming a.job_id or a.stage_id at all, even
 * folded away, stops MySQL counting off the candidate_id index, so the
 * counts keep a shorter statement for that case.
 */
final class ApplicationsQuery {

	/**
	 * The filter values for the predicates above, normalised.
	 *
	 * @param array<string, mixed> $args Keys: job (int), stage (int), candidate (int), search
	 *      (string; matched against first name, last name, email and the full name
	 *      in either order).
	 * @return array{job: int, candidate: int, stage: int, search: string, like: string, spaced: int}
	 */
	public static function filters( array $args ) {
		global $wpdb;

		$search = isset( $args['search'] ) ? (string) $args['search'] : '';

		return array(
			'job'       => isset( $args['job'] ) ? absint( $args['job'] ) : 0,
			'candidate' => isset( $args['candidate'] ) ? absint( $args['candidate'] ) : 0,
			'stage'     => isset( $args['stage'] ) ? absint( $args['stage'] ) : 0,
			'search'    => $search,
			'like'      => '%' . $wpdb->esc_like( $search ) . '%',
			'spaced'    => false === strpos( $search, ' ' ) ? 0 : 1,
		);
	}
}
