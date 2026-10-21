<?php
/**
 * Location term <-> locality meta sync.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the {@see JobTaxonomies::LOCATION} taxonomy and the free-text
 * `_vakanssi_job_locality` meta in sync so a job saved through the Job
 * details meta box is both correctly described (schema/eligibility, which
 * read the meta) and correctly filterable ([vakanssi_jobs location=…], which
 * queries the taxonomy). Before this class the two systems were populated by
 * separate UI (a text field vs. a block-editor sidebar panel) and routinely
 * drifted apart — jobs with locality text but no term silently vanished from
 * location-filtered listings.
 *
 * Term reuse is slug-based via {@see term_exists()} (WordPress's own
 * `sanitize_title()` comparison), so "tel aviv" and "Tel Aviv" resolve to the
 * same term. This is intentionally case/whitespace-insensitive; distinct
 * names that happen to slugify identically (e.g. accented variants) will also
 * merge — an accepted tradeoff for a single, coarse "pick or add" control.
 */
class LocationTermSync {

	/**
	 * Term meta key: ISO country code copied from the job that created the term.
	 */
	const TERM_META_COUNTRY = 'vakanssi_country';

	/**
	 * Option flagging that the one-time backfill has already run.
	 */
	const BACKFILL_OPTION = 'vakanssi_location_terms_backfilled';

	/**
	 * Sentinel posted value meaning "the add-new-location text field is in use".
	 */
	const NEW_TERM_VALUE = '__new';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_term_meta' ) );
		add_action( 'admin_init', array( $this, 'maybe_backfill' ) );
		add_action( 'edited_' . JobTaxonomies::LOCATION, array( $this, 'resync_renamed_term' ) );
	}

	/**
	 * Register the term meta that carries a location's ISO country code.
	 *
	 * @return void
	 */
	public function register_term_meta() {
		register_term_meta(
			JobTaxonomies::LOCATION,
			self::TERM_META_COUNTRY,
			array(
				'type'              => 'string',
				'single'            => true,
				'sanitize_callback' => array( new JobFields(), 'sanitize_country' ),
				'show_in_rest'      => false,
				'auth_callback'     => function () {
					return current_user_can( Capabilities::MANAGE_JOBS );
				},
			)
		);
	}

	/**
	 * Apply the location save contract for one job and return the canonical
	 * locality string to store in {@see JobFields::META_LOCALITY}.
	 *
	 * Contract:
	 *  - Numeric `$term_id_or_text` -> assign that existing term (replace,
	 *    single); posted locality text is ignored (the picker wins). If
	 *    `$country` is empty and the term carries a country, both the
	 *    `$country` by-ref argument and JobFields::META_COUNTRY are updated
	 *    from the term's country meta.
	 *  - `"__new"` or `""` (also the no-JS/legacy path) -> locality-text
	 *    driven: non-empty text finds-or-creates a term (copying $country onto
	 *    a newly created term) and assigns it; empty text clears the term
	 *    assignment (or assigns "Remote" for a remote-workplace job).
	 *
	 * @param int    $post_id         Job post id.
	 * @param string $term_id_or_text Posted `vakanssi_location_term` value: numeric id, "__new", or "".
	 * @param string $locality_text   Posted (unsanitised is fine; sanitised here) `vakanssi_locality` text.
	 * @param string $workplace       Sanitised workplace value (onsite|hybrid|remote).
	 * @param string $country         Sanitised country just written to JobFields::META_COUNTRY (by reference: may be filled from term meta).
	 * @return string Canonical locality string to store.
	 */
	public function sync( $post_id, $term_id_or_text, $locality_text, $workplace, &$country ) {
		$post_id       = (int) $post_id;
		$locality_text = trim( (string) $locality_text );

		// Branch 1: an existing term was explicitly picked. The picker wins
		// over any stray posted locality text.
		if ( is_numeric( $term_id_or_text ) && (int) $term_id_or_text > 0 ) {
			$term = get_term( (int) $term_id_or_text, JobTaxonomies::LOCATION );
			if ( $term && ! is_wp_error( $term ) ) {
				wp_set_object_terms( $post_id, array( $term->term_id ), JobTaxonomies::LOCATION, false );

				if ( '' === $country ) {
					$term_country = (string) get_term_meta( $term->term_id, self::TERM_META_COUNTRY, true );
					if ( '' !== $term_country ) {
						$country = $term_country;
						update_post_meta( $post_id, JobFields::META_COUNTRY, $term_country );
					}
				}

				return $term->name;
			}
			// Fall through to text-driven handling if the posted id no longer
			// resolves to a real term (e.g. deleted between render and save).
		}

		// Branch 2: "__new" / "" / stale id — locality-text driven.
		if ( '' !== $locality_text ) {
			$term_id = $this->find_or_create_term( $locality_text, $country );
			$term    = get_term( $term_id, JobTaxonomies::LOCATION );
			wp_set_object_terms( $post_id, array( $term_id ), JobTaxonomies::LOCATION, false );

			return $term && ! is_wp_error( $term ) ? $term->name : $locality_text;
		}

		// Empty locality: remote jobs still need to be filterable, so they
		// get the "Remote" term and an intentionally empty locality meta.
		if ( 'remote' === $workplace ) {
			$term_id = $this->find_or_create_term( 'Remote', '' );
			wp_set_object_terms( $post_id, array( $term_id ), JobTaxonomies::LOCATION, false );

			return '';
		}

		// Onsite/hybrid with an emptied locality: clear the assignment.
		wp_set_object_terms( $post_id, array(), JobTaxonomies::LOCATION, false );

		return '';
	}

	/**
	 * Find a location term by (slug-insensitive) name, or create it.
	 *
	 * @param string $name    Term name.
	 * @param string $country ISO country code to store as term meta when the term is newly created.
	 * @return int Term id.
	 */
	private function find_or_create_term( $name, $country ) {
		// Both callers pass an already-unslashed name, and term_exists() and
		// wp_insert_term() each wp_unslash() what they are given, so the name is
		// re-slashed for them or a typed backslash is lost from the term.
		$slashed  = wp_slash( (string) $name );
		$existing = term_exists( $slashed, JobTaxonomies::LOCATION );
		if ( $existing ) {
			return (int) ( is_array( $existing ) ? $existing['term_id'] : $existing );
		}

		$inserted = wp_insert_term( $slashed, JobTaxonomies::LOCATION );
		if ( is_wp_error( $inserted ) ) {
			// Duplicate-insert race: WordPress returns a WP_Error carrying the
			// existing term id rather than failing outright — reuse it.
			$data = $inserted->get_error_data( 'term_exists' );
			if ( $data ) {
				return (int) $data;
			}
			$existing_ids = $inserted->get_error_data();
			if ( is_array( $existing_ids ) && isset( $existing_ids['term_id'] ) ) {
				return (int) $existing_ids['term_id'];
			}

			// Truly unrecoverable: re-check by slug once more before giving up.
			$fallback = term_exists( $slashed, JobTaxonomies::LOCATION );
			return $fallback ? (int) ( is_array( $fallback ) ? $fallback['term_id'] : $fallback ) : 0;
		}

		$term_id = (int) $inserted['term_id'];
		if ( '' !== $country ) {
			update_term_meta( $term_id, self::TERM_META_COUNTRY, $country );
		}

		return $term_id;
	}

	/**
	 * One-time backfill: assign a location term to every job that currently
	 * has none, using its existing locality/workplace meta. Gated on the
	 * MANAGE_JOBS capability (so it only runs for a job-capable admin visit)
	 * and on an option so it only ever runs once.
	 *
	 * @return void
	 */
	public function maybe_backfill() {
		if ( '1' === get_option( self::BACKFILL_OPTION ) ) {
			return;
		}
		if ( ! current_user_can( Capabilities::MANAGE_JOBS ) ) {
			return;
		}

		$job_ids = get_posts(
			array(
				'post_type'      => JobPostType::POST_TYPE,
				// 'any' skips statuses excluded from search; the sample status is
				// one (SampleJobs) and its jobs carry locations too.
				'post_status'    => array( 'any', SampleJobs::STATUS ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		foreach ( $job_ids as $job_id ) {
			$existing = wp_get_object_terms( $job_id, JobTaxonomies::LOCATION, array( 'fields' => 'ids' ) );
			if ( ! empty( $existing ) ) {
				continue;
			}

			$locality  = (string) get_post_meta( $job_id, JobFields::META_LOCALITY, true );
			$workplace = (string) get_post_meta( $job_id, JobFields::META_WORKPLACE, true );
			$country   = (string) get_post_meta( $job_id, JobFields::META_COUNTRY, true );

			if ( '' !== $locality ) {
				$term_id = $this->find_or_create_term( $locality, $country );
				wp_set_object_terms( $job_id, array( $term_id ), JobTaxonomies::LOCATION, false );
			} elseif ( 'remote' === $workplace ) {
				$term_id = $this->find_or_create_term( 'Remote', '' );
				wp_set_object_terms( $job_id, array( $term_id ), JobTaxonomies::LOCATION, false );
			}
		}

		update_option( self::BACKFILL_OPTION, '1' );
	}

	/**
	 * When a Location term is renamed, resync `META_LOCALITY` (only) on every
	 * job currently assigned to it. `display_label` is user-authored free
	 * text and is never touched here.
	 *
	 * @param int $term_id Renamed term id.
	 * @return void
	 */
	public function resync_renamed_term( $term_id ) {
		$term = get_term( (int) $term_id, JobTaxonomies::LOCATION );
		if ( ! $term || is_wp_error( $term ) ) {
			return;
		}

		$job_ids = get_posts(
			array(
				'post_type'      => JobPostType::POST_TYPE,
				// 'any' skips statuses excluded from search; the sample status is
				// one (SampleJobs) and its jobs carry locations too.
				'post_status'    => array( 'any', SampleJobs::STATUS ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- unbounded on purpose, ids only: every job tagged with the location term an admin just renamed (edited_ hook), so each one's stored locality text can be resynced.
					array(
						'taxonomy' => JobTaxonomies::LOCATION,
						'field'    => 'term_id',
						'terms'    => array( $term->term_id ),
					),
				),
			)
		);

		foreach ( $job_ids as $job_id ) {
			update_post_meta( $job_id, JobFields::META_LOCALITY, $term->name );
		}
	}
}
