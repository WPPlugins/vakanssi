<?php
/**
 * The name staff see for a job that has no title.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress lets a job be saved, published and applied to with an empty
 * title. Every staff list that printed the title as-is then showed a blank:
 * an empty option in the Applications job filter, a card with no job line, a
 * Hiring HQ row with no name, an export cell that says nothing. Core solves
 * the same problem in its own lists with `_draft_or_post_title()`, which
 * prints "(no title)"; this is that wording for Vakanssi's staff screens.
 *
 * It is a DISPLAY fallback, applied where a person reads the title. The
 * stored `job_title` snapshot, REST payloads, outgoing event payloads,
 * merge tags and the personal-data export keep the empty string, so nothing
 * downstream receives a translated placeholder as if it were the job's name.
 */
final class JobTitle {

	/**
	 * Whether a title shows nothing to a reader.
	 *
	 * PHP's trim() strips only ASCII whitespace, so a title of one no-break space
	 * passed as a name and printed a blank option. {@see VisibleText} is the
	 * plugin's rule for that. Callers hold the title either as get_the_title()
	 * returns it (entities, so "&nbsp;") or decoded, so the check runs on the
	 * decoded text.
	 *
	 * @param string $title Job title as the caller holds it.
	 * @return bool
	 */
	public static function is_blank( $title ) {
		return ! VisibleText::has_visible( html_entity_decode( (string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * The title to show staff: the title itself, or "(no title)" when it has
	 * no visible character (empty, spaces of any kind, zero-width characters).
	 *
	 * The value is returned unchanged otherwise, so the caller's encoding
	 * (get_the_title() entities, or decoded plain text) is preserved.
	 *
	 * @param string|null $title Job title as the caller holds it.
	 * @return string
	 */
	public static function label( $title ) {
		$title = (string) $title;

		return self::is_blank( $title ) ? __( '(no title)', 'vakanssi' ) : $title;
	}

	/**
	 * The job name to show staff for an application row.
	 *
	 * An application stores the job's title once, when it is created, and
	 * nothing refreshes it. So an empty snapshot means the job was untitled
	 * then, not necessarily now: the job's current title is used when it has
	 * one, and "(no title)" only when it still has none (or the job is gone,
	 * in which case it never had one). "(unspecified)" is for a row with no
	 * job at all. The board and drawer apply the same rule in pipeline.js.
	 * The current title is read without core's "Private: " prefix; see
	 * {@see current()}.
	 *
	 * @param string|null $stored The row's `job_title` snapshot.
	 * @param int|string  $job_id The row's `job_id`.
	 * @return string
	 */
	public static function for_job( $stored, $job_id ) {
		$stored = (string) $stored;
		if ( ! self::is_blank( $stored ) ) {
			return $stored;
		}

		$job_id = (int) $job_id;
		if ( $job_id <= 0 ) {
			return __( '(unspecified)', 'vakanssi' );
		}

		return self::label( self::current( $job_id ) );
	}

	/**
	 * A job's current title in the same form as the stored snapshot
	 * (get_the_title(): filtered, entities and all) but without core's
	 * "Private: " / "Protected: " prefixes, which get_the_title() adds outside
	 * wp-admin (a REST request, a CSV download) and which no snapshot carries.
	 *
	 * @param int $job_id Job id.
	 * @return string '' when the job has no title or no longer exists.
	 */
	public static function current( $job_id ) {
		$job_id = (int) $job_id;
		if ( $job_id <= 0 ) {
			return '';
		}

		$post = get_post( $job_id );
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}

		// get_the_title() adds the prefix from the post's own password and
		// status, so a copy with neither gets the title with every other
		// `the_title` filter applied as usual. Nothing is written back.
		$bare                = clone $post;
		$bare->post_password = '';
		$bare->post_status   = 'publish';

		return (string) get_the_title( $bare );
	}

	/**
	 * Fold a "per job" report's empty-snapshot rows into the row they now
	 * belong to.
	 *
	 * Reports group by `(job_id, job_title)`, so a job applied to while
	 * untitled and named later has two rows: one with an empty snapshot, one
	 * with the name. Both are shown by the job's current name, which listed
	 * the same job twice with its count split. An empty-snapshot row whose
	 * job's current title matches another row of the same job is added into
	 * that row; one that matches none (the job is still untitled, or was
	 * renamed again) is kept and named by {@see for_job()}. Rows of a renamed
	 * job that both carry a title stay apart, as they always have.
	 *
	 * @param array<int, array<string, mixed>> $rows     Rows with `job_id` and `job_title`.
	 * @param string[]                         $sum_keys Counts to add together.
	 * @param string[]                         $max_keys Values to keep the larger of.
	 * @return array<int, array<string, mixed>> Rows, in their original order minus the folded ones.
	 */
	public static function fold_untitled_rows( array $rows, array $sum_keys, array $max_keys = array() ) {
		$rows = array_values( $rows );
		$drop = array();

		foreach ( $rows as $i => $row ) {
			if ( ! self::is_blank( (string) $row['job_title'] ) || (int) $row['job_id'] <= 0 ) {
				continue;
			}

			$current = self::current( (int) $row['job_id'] );
			if ( self::is_blank( $current ) ) {
				continue;
			}

			foreach ( $rows as $j => $other ) {
				if ( $j === $i || isset( $drop[ $j ] ) || (int) $other['job_id'] !== (int) $row['job_id'] || (string) $other['job_title'] !== $current ) {
					continue;
				}
				foreach ( $sum_keys as $key ) {
					$rows[ $j ][ $key ] = (int) $other[ $key ] + (int) $row[ $key ];
				}
				foreach ( $max_keys as $key ) {
					$rows[ $j ][ $key ] = max( (int) $other[ $key ], (int) $row[ $key ] );
				}
				$drop[ $i ] = true;
				break;
			}
		}

		return array_values( array_diff_key( $rows, $drop ) );
	}

	/**
	 * Most first, and otherwise in the order the rows came in.
	 *
	 * For a report after {@see fold_untitled_rows()}: a folded row grows, so
	 * the list is re-sorted by count, and ties keep each row's position in
	 * the query (its collation, its id tiebreak). A PHP string comparison
	 * would not reproduce that order: "Zed" would jump ahead of "Éclair", and
	 * which of two tied jobs made a limit would depend on an unrelated job's
	 * history. The folded row itself keeps the position it had at its
	 * smaller, pre-fold count, so it sorts after the jobs it now ties with.
	 * Rows already in count order come back unchanged. usort() is not stable
	 * before PHP 8, so the position is compared explicitly.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows in query order.
	 * @param string                           $key  Count to sort by.
	 * @return array<int, array<string, mixed>>
	 */
	public static function by_count_then_position( array $rows, $key ) {
		$rows = array_values( $rows );
		$pos  = array_keys( $rows );
		usort(
			$pos,
			static function ( $a, $b ) use ( $rows, $key ) {
				$diff = (int) $rows[ $b ][ $key ] - (int) $rows[ $a ][ $key ];

				return 0 !== $diff ? $diff : $a - $b;
			}
		);

		$sorted = array();
		foreach ( $pos as $i ) {
			$sorted[] = $rows[ $i ];
		}

		return $sorted;
	}
}
