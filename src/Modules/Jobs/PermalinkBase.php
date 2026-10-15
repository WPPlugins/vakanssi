<?php
/**
 * Job permalink base resolution and rewrite-collision detection.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the URL base the job post type registers under (`/jobs/` by default,
 * configurable in Settings) and detects foreign claims on that base.
 *
 * Two public post types cannot share one rewrite base: WordPress keys rewrite
 * rules by regex, so the loser's permalinks 404 site-wide (observed with
 * WP Job Openings, whose default base is also `jobs`). Detection powers the
 * admin warning, the one-click fix, Site Health, and activation-time
 * auto-avoidance — see {@see PermalinkConflicts} and {@see \Vakanssi\Core\Activator}.
 */
final class PermalinkBase {

	/**
	 * Default URL base.
	 */
	const DEFAULT_BASE = 'jobs';

	/**
	 * Alternate bases tried, in order, when one is already claimed.
	 */
	const CANDIDATES = array( 'careers', 'positions', 'openings', 'vacancies' );

	/**
	 * Last-resort base; the plugin prefix makes a foreign claim implausible.
	 */
	const FALLBACK = 'vakanssi-jobs';

	/**
	 * The effective, sanitised job URL base.
	 *
	 * @return string
	 */
	public static function base() {
		$base = sanitize_title( (string) vakanssi_setting( 'permalink_base', self::DEFAULT_BASE ) );
		if ( '' === $base ) {
			$base = self::DEFAULT_BASE;
		}

		/**
		 * Filter the URL base the job post type registers under (rewrite slug
		 * and archive). Sanitised with `sanitize_title()` after filtering.
		 *
		 * @param string $base URL base, e.g. `jobs`.
		 */
		$base = sanitize_title( (string) apply_filters( 'vakanssi/jobs/permalink_base', $base ) );

		return '' === $base ? self::DEFAULT_BASE : $base;
	}

	/**
	 * Foreign claims on a URL base.
	 *
	 * Scans every registered post type (rewrite slug or archive base), every
	 * registered taxonomy (rewrite slug), and top-level pages — anything that
	 * would compete with our rewrite rules. Our own registrations are skipped.
	 *
	 * @param string|null $base          Base to check; defaults to the configured base.
	 * @param bool        $include_pages Whether to look up a published page at the
	 *                                   base (one query). Callers that ignore page
	 *                                   claims (page mode adopting a page's own
	 *                                   slug) pass false and skip it.
	 * @return array<int, array{type: string, id: string, label: string}>
	 */
	public static function conflicts( $base = null, $include_pages = true ) {
		$base      = null === $base ? self::base() : sanitize_title( (string) $base );
		$conflicts = array();

		if ( '' === $base ) {
			return $conflicts;
		}

		foreach ( get_post_types( array(), 'objects' ) as $post_type ) {
			if ( JobPostType::POST_TYPE === $post_type->name ) {
				continue;
			}

			$slug    = isset( $post_type->rewrite['slug'] ) ? $post_type->rewrite['slug'] : '';
			$archive = is_string( $post_type->has_archive ) ? $post_type->has_archive : ( true === $post_type->has_archive ? $slug : '' );

			if ( $base === $slug || $base === $archive ) {
				$conflicts[] = array(
					'type'  => 'post_type',
					'id'    => $post_type->name,
					'label' => $post_type->label ? $post_type->label : $post_type->name,
				);
			}
		}

		foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy ) {
			if ( in_array( $taxonomy->name, array( JobTaxonomies::DEPARTMENT, JobTaxonomies::LOCATION ), true ) ) {
				continue;
			}

			if ( isset( $taxonomy->rewrite['slug'] ) && $base === $taxonomy->rewrite['slug'] ) {
				$conflicts[] = array(
					'type'  => 'taxonomy',
					'id'    => $taxonomy->name,
					'label' => $taxonomy->label ? $taxonomy->label : $taxonomy->name,
				);
			}
		}

		// A published page competes only with the ARCHIVE rewrite rule — single
		// job URLs match the CPT rule before the page catch-all. With the
		// archive disabled, a page at the base is the intended setup, not a
		// conflict.
		if ( $include_pages && ! vakanssi_setting( 'disable_archive', false ) ) {
			$page = get_page_by_path( $base );
			if ( $page instanceof \WP_Post && 'publish' === $page->post_status ) {
				$conflicts[] = array(
					'type'  => 'page',
					'id'    => (string) $page->ID,
					'label' => $page->post_title,
				);
			}
		}

		return $conflicts;
	}

	/**
	 * First candidate base with no foreign claims.
	 *
	 * @return string
	 */
	public static function first_free() {
		foreach ( self::CANDIDATES as $candidate ) {
			if ( array() === self::conflicts( $candidate ) ) {
				return $candidate;
			}
		}

		return self::FALLBACK;
	}
}
