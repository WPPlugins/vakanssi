<?php
/**
 * Job matching for the ATS candidate import.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

use Vakanssi\Modules\Jobs\JobEligibility;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Matches a job title from the file to this site's jobs, and creates the
 * missing ones as drafts.
 *
 * A title matches an existing job of any status except trashed (case- and
 * space-folded, entities decoded); with several, the oldest wins. A title
 * that matches nothing becomes a **draft** job with the title only, marked
 * `_vakanssi_import_source = ats`, so it is never public until someone
 * publishes it. Its closing date is the day before the import, so it is
 * also closed to applications: publishing an old job to look at it does
 * not reopen it ({@see JobEligibility::closed_by_expiry()}).
 */
final class AtsJobs {

	/**
	 * Post meta holding the other system's job id on a job this import created.
	 */
	const EXTERNAL_META = '_vakanssi_import_ats_job_id';

	/**
	 * Folded title => job id, loaded once.
	 *
	 * @var array<string, int>|null
	 */
	private $by_fold = null;

	/**
	 * A title folded for matching.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public static function fold( $title ) {
		$title = html_entity_decode( (string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$title = function_exists( 'mb_strtolower' ) ? mb_strtolower( $title, 'UTF-8' ) : strtolower( $title );
		$title = preg_replace( '/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{3000}]+/u', ' ', $title );

		return trim( (string) $title );
	}

	/**
	 * The existing job a title matches, or 0.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	public function find( $title ) {
		$this->load();
		$fold = self::fold( $title );

		return '' !== $fold && isset( $this->by_fold[ $fold ] ) ? (int) $this->by_fold[ $fold ] : 0;
	}

	/**
	 * The job for a title: the match, or a new draft.
	 *
	 * @param string $title       Title (already clean, single line).
	 * @param string $external_id The other system's job id, '' when none.
	 * @return int Job id, 0 on failure.
	 */
	public function find_or_create( $title, $external_id ) {
		$found = $this->find( $title );
		if ( $found > 0 ) {
			return $found;
		}

		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => JobPostType::POST_TYPE,
					'post_title'  => sanitize_text_field( (string) $title ),
					'post_status' => 'draft',
				)
			),
			true
		);
		if ( is_wp_error( $id ) || (int) $id <= 0 ) {
			return 0;
		}
		$id = (int) $id;
		update_post_meta( $id, '_vakanssi_import_source', 'ats' );
		update_post_meta( $id, JobFields::META_VALID_THROUGH, wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) );
		if ( '' !== (string) $external_id ) {
			update_post_meta( $id, self::EXTERNAL_META, wp_slash( sanitize_text_field( (string) $external_id ) ) );
		}
		$this->by_fold[ self::fold( $title ) ] = $id;

		return $id;
	}

	/**
	 * Forget what was loaded (after a rolled-back batch).
	 *
	 * @return void
	 */
	public function reset() {
		$this->by_fold = null;
	}

	/**
	 * Load every job's title once.
	 *
	 * @return void
	 */
	private function load() {
		global $wpdb;

		if ( null !== $this->by_fold ) {
			return;
		}
		$this->by_fold = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one read of every job title for an admin import; WP_Query would load whole posts, and the match must see drafts and private jobs.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title FROM %i WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ORDER BY ID ASC",
				$wpdb->posts,
				JobPostType::POST_TYPE
			),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$fold = self::fold( (string) $row['post_title'] );
			if ( '' !== $fold && ! isset( $this->by_fold[ $fold ] ) ) {
				$this->by_fold[ $fold ] = (int) $row['ID'];
			}
		}
	}
}
