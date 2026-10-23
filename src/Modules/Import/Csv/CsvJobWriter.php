<?php
/**
 * Create one Vakanssi job from a normalized CSV row.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Csv;

use Vakanssi\Modules\Import\LocationCountry;
use Vakanssi\Modules\Import\Sources\AbstractSource;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\JobTaxonomies;
use Vakanssi\Modules\Jobs\TermNames;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists a normalized row (from ColumnMap) as a vakanssi_job. Uses the same
 * explicit sanitization the competitor import uses, because the importer runs
 * as an admin with unfiltered_html.
 */
final class CsvJobWriter {

	/**
	 * Department and location names the last create() skipped.
	 *
	 * @var array<int, array{taxonomy: string, name: string}>
	 */
	private $skipped = array();

	/**
	 * @param array<string,mixed> $data    Normalized row (ColumnMap::apply()['data']).
	 * @param bool                $publish Publish (true) or import as draft (false).
	 * @return int New job id, or 0 on failure.
	 */
	public function create( array $data, $publish ) {
		$this->skipped = array();

		$new_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => JobPostType::POST_TYPE,
					'post_title'   => sanitize_text_field( (string) $data['title'] ),
					// clean_source_html() first: kses alone leaves script inner
					// text behind as stray prose.
					'post_content' => wp_kses_post( \Vakanssi\Modules\Import\Sources\AbstractSource::clean_source_html( (string) ( isset( $data['description'] ) ? $data['description'] : '' ) ) ),
					'post_status'  => $publish ? 'publish' : 'draft',
				)
			),
			true
		);

		if ( is_wp_error( $new_id ) || (int) $new_id <= 0 ) {
			return 0;
		}
		$new_id = (int) $new_id;

		update_post_meta( $new_id, '_vakanssi_import_source', 'csv' );

		if ( '' !== (string) $data['location'] ) {
			$this->assign_terms( $new_id, array( (string) $data['location'] ), JobTaxonomies::LOCATION );
			if ( '' !== TermNames::usable( $data['location'] ) ) {
				// update_post_meta() unslashes; slashed so a backslash in the
				// location survives and a re-import finds this job again.
				update_post_meta( $new_id, JobFields::META_DISPLAY_LABEL, wp_slash( sanitize_text_field( (string) $data['location'] ) ) );
				// Google for Jobs withholds the whole schema without a country
				// code; derive it when the location names one (conservatively).
				LocationCountry::apply( $new_id, array( (string) $data['location'] ) );
			}
		}
		if ( '' !== (string) $data['department'] ) {
			$this->assign_terms( $new_id, array( (string) $data['department'] ), JobTaxonomies::DEPARTMENT );
		}
		if ( '' !== (string) $data['employment'] ) {
			update_post_meta( $new_id, JobFields::META_EMPLOYMENT, sanitize_text_field( (string) $data['employment'] ) );
		}
		if ( '' !== (string) $data['workplace'] ) {
			update_post_meta( $new_id, JobFields::META_WORKPLACE, sanitize_text_field( (string) $data['workplace'] ) );
		}
		if ( '' !== (string) $data['apply_url'] ) {
			update_post_meta( $new_id, JobFields::META_APPLY_URL, esc_url_raw( (string) $data['apply_url'] ) );
		}
		if ( '' !== (string) $data['valid_through'] ) {
			update_post_meta( $new_id, JobFields::META_VALID_THROUGH, sanitize_text_field( (string) $data['valid_through'] ) );
		}
		if ( is_array( $data['salary'] ) ) {
			$s      = $data['salary'];
			$fields = new JobFields();
			update_post_meta( $new_id, JobFields::META_SALARY_MODE, 'range' === $s['mode'] ? 'range' : 'exact' );
			// sanitize_decimal REJECTS anything that is not a single number —
			// stripping non-digits here is what turned "50,000-70,000" into
			// 5000070000. ColumnMap has already parsed ranges into min/max.
			update_post_meta( $new_id, JobFields::META_SALARY_MIN, $fields->sanitize_decimal( (string) $s['min'] ) );
			if ( '' !== (string) $s['max'] ) {
				update_post_meta( $new_id, JobFields::META_SALARY_MAX, $fields->sanitize_decimal( (string) $s['max'] ) );
			}
			update_post_meta( $new_id, JobFields::META_SALARY_CURRENCY, sanitize_text_field( (string) $s['currency'] ) );
			if ( '' !== (string) $s['unit'] ) {
				update_post_meta( $new_id, JobFields::META_SALARY_UNIT, sanitize_text_field( (string) $s['unit'] ) );
			}
		}

		return $new_id;
	}

	/**
	 * The id of an existing job that this row would duplicate, or 0.
	 *
	 * Re-running the same CSV used to silently double the job board — the
	 * competitor importer dedupes, so the two behaved inconsistently. Matching
	 * is on title plus location, because the same title at two locations is a
	 * genuinely different opening. Import stays CREATE-ONLY: a match is skipped
	 * or reported, never updated in place.
	 *
	 * @param string $title    Job title.
	 * @param string $location Location display label ('' when unmapped).
	 * @return int Existing job id, or 0.
	 */
	public function existing_job_id( $title, $location ) {
		$title = trim( sanitize_text_field( (string) $title ) );
		if ( '' === $title ) {
			return 0;
		}

		$query = array(
			'post_type'        => JobPostType::POST_TYPE,
			'post_status'      => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page'   => 20,
			'fields'           => 'ids',
			'title'            => $title,
			'no_found_rows'    => true,
			'suppress_filters' => false,
		);

		$ids = get_posts( $query );
		if ( ! $ids ) {
			return 0;
		}

		$location = trim( sanitize_text_field( (string) $location ) );
		// A location that cannot be a term ("???") is not stored, so it
		// counts as unmapped here too.
		if ( '' === TermNames::usable( $location ) ) {
			$location = '';
		}
		foreach ( $ids as $id ) {
			$existing = trim( (string) get_post_meta( (int) $id, JobFields::META_DISPLAY_LABEL, true ) );
			// An unmapped location column matches on title alone; otherwise the
			// labels must agree (case-insensitively).
			if ( '' === $location || 0 === strcasecmp( $existing, $location ) ) {
				return (int) $id;
			}
		}

		return 0;
	}

	/**
	 * Department and location names the last create() skipped because they
	 * cannot be a term ("???", an em dash), for the import log.
	 *
	 * @return array<int, array{taxonomy: string, name: string}>
	 */
	public function skipped_terms() {
		return $this->skipped;
	}

	/**
	 * Ensure terms exist and assign them, through the rule every importer
	 * shares (AbstractSource::assign_term_names()), noting skipped names.
	 *
	 * @param int      $new_id   Job id.
	 * @param string[] $names    Term names.
	 * @param string   $taxonomy Taxonomy.
	 * @return void
	 */
	private function assign_terms( $new_id, array $names, $taxonomy ) {
		foreach ( AbstractSource::assign_term_names( $new_id, $names, $taxonomy ) as $name ) {
			$this->skipped[] = array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
			);
		}
	}
}
