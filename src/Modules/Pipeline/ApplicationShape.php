<?php
/**
 * Shared application row shaper.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Support\JobTitle;
use Vakanssi\Support\Monogram;
use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalises a raw `applications` (+ optionally joined `candidates`) DB row
 * into the API shape shared by every surface that lists or shows an
 * application: {@see \Vakanssi\Rest\Routes\ApplicationsController} (list +
 * drawer) and any other feed of application rows. Extracted so the shape
 * can never fork between callers — change it once, here, and every surface
 * picks it up; each caller's own tests (see class docblock in the two
 * consuming call sites) guard against a behaviour regression on extraction.
 *
 * Two input-row variants are supported (unchanged from before the
 * extraction):
 *  - a JOIN-backed row (the list query, and the like) that
 *    additionally carries `has_cv`, `is_new`, and `related_count`;
 *  - the single-application drawer's repository row (no JOIN, no those
 *    three keys) — they are omitted from the output entirely rather than
 *    false-defaulted, since the query never actually checked them.
 *
 * Needs no database (only `Monogram`, itself WP-free, and `__()` for the
 * source names) so it stays unit-testable without one.
 */
final class ApplicationShape {

	/**
	 * Shape one row.
	 *
	 * @param array<string, mixed> $row Row: application columns, plus (when
	 *                                   joined) the candidate's first_name/
	 *                                   last_name/email and the has_cv/is_new/
	 *                                   related_count subquery columns.
	 * @return array<string, mixed>
	 */
	public static function shape( array $row ) {
		$name = trim( ( isset( $row['first_name'] ) ? $row['first_name'] : '' ) . ' ' . ( isset( $row['last_name'] ) ? $row['last_name'] : '' ) );

		$shaped = array(
			'id'             => (int) $row['id'],
			'job_id'         => (int) $row['job_id'],
			// Stored as get_the_title() returns it (`&#8217;`); the board and
			// drawer render this JSON as text, so it is decoded once here.
			'job_title'      => PlainText::from_html( self::job_title( $row ) ),
			'candidate_id'   => (int) $row['candidate_id'],
			'candidate_name' => $name,
			'email'          => isset( $row['email'] ) ? $row['email'] : '',
			'stage_id'       => (int) $row['stage_id'],
			'status'         => isset( $row['status'] ) ? $row['status'] : 'active',
			'rating'         => (int) $row['rating'],
			'source'         => isset( $row['source'] ) ? (string) $row['source'] : '',
			'source_label'   => self::source_label( isset( $row['source'] ) ? (string) $row['source'] : '' ),
			'created_at'     => isset( $row['created_at'] ) ? $row['created_at'] : null,
			'updated_at'     => isset( $row['updated_at'] ) ? $row['updated_at'] : null,
			'monogram'       => Monogram::for_candidate( (int) $row['candidate_id'], $name ),
		);

		// `has_cv` is only present on the JOIN-backed list/delta query; the
		// drawer's repository row (ApplicationRepository::find(), no JOIN)
		// doesn't carry it, so we omit the key entirely rather than emit a
		// false negative.
		if ( array_key_exists( 'has_cv', $row ) ) {
			$shaped['has_cv'] = (bool) $row['has_cv'];
		}

		if ( array_key_exists( 'is_new', $row ) ) {
			$shaped['is_new'] = (bool) $row['is_new'];
		}

		// Present only on the JOIN-backed query; drives the card's "+N other
		// applications" pill.
		if ( array_key_exists( 'related_count', $row ) ) {
			$shaped['related_count'] = (int) $row['related_count'];
		}

		return $shaped;
	}

	/**
	 * The row's job title: its snapshot, or the job's current title when the
	 * snapshot is empty.
	 *
	 * The snapshot is written once, when the application is created, so a job
	 * that was untitled then and has been named since would otherwise reach
	 * the board as an empty title (shown as "(no title)") while the list,
	 * the drawer history and the exports show its name. Still '' when the job
	 * has no title now either; the display fallback lives in the client.
	 *
	 * @param array<string, mixed> $row Application row.
	 * @return string
	 */
	private static function job_title( array $row ) {
		$title = isset( $row['job_title'] ) ? (string) $row['job_title'] : '';
		// The same blank rule as JobTitle (a no-break or zero-width space is
		// no title), so the board and the server screens agree.
		if ( JobTitle::is_blank( $title ) && ! empty( $row['job_id'] ) ) {
			$title = JobTitle::current( (int) $row['job_id'] );
		}

		return $title;
	}

	/**
	 * People-facing names for the `source` values the plugin itself writes.
	 *
	 * One list for every surface that shows an application's source to a
	 * person (the drawer, the printed sheet, Hiring HQ), so the same stored
	 * value cannot read "Careers page" on one screen and "native" on another.
	 *
	 * @return array<string, string>
	 */
	public static function source_labels() {
		return array(
			'native'       => __( 'Careers page', 'vakanssi' ),
			'careers_page' => __( 'Careers page', 'vakanssi' ),
			'manual'       => __( 'Added manually', 'vakanssi' ),
			'linkedin'     => __( 'LinkedIn', 'vakanssi' ),
			'indeed'       => __( 'Indeed', 'vakanssi' ),
			'referral'     => __( 'Referral', 'vakanssi' ),
			'sourced'      => __( 'Sourced', 'vakanssi' ),
			'import'       => __( 'Imported', 'vakanssi' ),
			'wpjm'         => __( 'Imported from WP Job Manager', 'vakanssi' ),
			'wpjo'         => __( 'Imported from WP Job Openings', 'vakanssi' ),
			'sjb'          => __( 'Imported from Simple Job Board', 'vakanssi' ),
		);
	}

	/**
	 * The name to show for one stored `source` value.
	 *
	 * A value the plugin writes gets its name (matched ignoring case and
	 * surrounding spaces). An unknown slug is de-slugged: letters and digits
	 * joined by `_` or `-` in any case (`job_fair_2026`, `JOB-FAIR`), or one
	 * all-lowercase word (`facebook`), reads "Job fair 2026", "Job fair",
	 * "Facebook"; it is still the customer's data. Case is ignored because
	 * Hiring HQ groups sources by a case-insensitive column, so `JOB_FAIR` and
	 * `job_fair` are one row there and must be one name everywhere. Anything
	 * else ("LinkedIn Ads", "SEO") was typed by a person into the free-text
	 * source field, so it is shown exactly as stored.
	 *
	 * @param string $source Stored `source` value.
	 * @return string
	 */
	public static function source_label( $source ) {
		$source = (string) $source;
		$labels = self::source_labels();
		$key    = strtolower( trim( $source ) );

		if ( isset( $labels[ $key ] ) ) {
			return $labels[ $key ];
		}

		$trimmed = trim( $source );
		if ( 1 === preg_match( '/^[a-z0-9]+(?:[_-][a-z0-9]+)+$/i', $trimmed ) || 1 === preg_match( '/^[a-z0-9]+$/', $trimmed ) ) {
			return ucfirst( str_replace( array( '_', '-' ), ' ', strtolower( $trimmed ) ) );
		}

		return $source;
	}
}
