<?php
/**
 * SEO-plugin JobPosting coexistence.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guarantees a single canonical JobPosting entity per job.
 *
 * Vakanssi owns the job fields, so by default it owns the JobPosting markup. When
 * owned, this strips any JobPosting that Rank Math, Yoast or All in One SEO would
 * emit for a job page (via their schema-graph filters — no HTML scraping), so two
 * sources never collide. Only the JobPosting piece is removed: title, canonical,
 * Open Graph and the rest of each plugin's graph are deliberately left alone.
 *
 * The owner is configurable (Settings → Jobs & Careers → Job search & SEO) and an
 * admin notice flags the situation on the job editor:
 *
 * - `vakanssi` — we emit, everyone else's JobPosting is removed.
 * - `defer`    — we stay silent, the SEO plugin owns it.
 * - `off`      — nobody emits: we stay silent AND everyone else is removed.
 */
class SeoCoexistence {

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		$owner = JobPostingSchema::schema_owner();

		// `vakanssi` strips so ours is the only JobPosting; `off` strips so
		// there is none at all. Only `defer` leaves other plugins alone.
		if ( 'vakanssi' !== $owner && 'off' !== $owner ) {
			return;
		}

		add_filter( 'rank_math/json_ld', array( $this, 'strip_rank_math' ), 99 );
		add_filter( 'wpseo_schema_graph', array( $this, 'strip_graph' ), 99 );
		add_filter( 'aioseo_schema_output', array( $this, 'strip_graph' ), 99 );

		// The notice explains that Vakanssi is the source; under `off` there is
		// no source, so it would be untrue.
		if ( 'vakanssi' === $owner ) {
			add_action( 'admin_notices', array( $this, 'conflict_notice' ) );
		}
	}

	/**
	 * Remove Rank Math's JobPosting entity on job surfaces.
	 *
	 * @param array<string, mixed> $data Rank Math JSON-LD entities.
	 * @return array<string, mixed>
	 */
	public function strip_rank_math( $data ) {
		if ( ! $this->is_job_surface() || ! is_array( $data ) ) {
			return $data;
		}

		foreach ( $data as $key => $entity ) {
			if ( is_array( $entity ) && $this->is_job_posting( $entity ) ) {
				unset( $data[ $key ] );
			}
		}

		return $data;
	}

	/**
	 * Remove a JobPosting piece from a vendor `@graph` list on job surfaces.
	 *
	 * Shared by Yoast (`wpseo_schema_graph`) and All in One SEO
	 * (`aioseo_schema_output`) — both pass a plain list of graph pieces, unlike
	 * Rank Math's keyed entity map.
	 *
	 * @param array<int, mixed> $graph Vendor schema graph pieces.
	 * @return array<int, mixed>
	 */
	public function strip_graph( $graph ) {
		if ( ! $this->is_job_surface() || ! is_array( $graph ) ) {
			return $graph;
		}

		$graph = array_filter(
			$graph,
			function ( $piece ) {
				return ! ( is_array( $piece ) && $this->is_job_posting( $piece ) );
			}
		);

		return array_values( $graph );
	}

	/**
	 * Notice on the job editor when another SEO plugin is active.
	 *
	 * @return void
	 */
	public function conflict_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || JobPostType::POST_TYPE !== $screen->post_type ) {
			return;
		}
		if ( ! $this->seo_plugin_active() ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%s</p></div>',
			esc_html__( 'Vakanssi is the source of Google-for-Jobs structured data for jobs; the active SEO plugin\'s JobPosting output is suppressed for these pages to avoid duplicates. Change this under Hiring → Settings → Jobs & Careers → Job search & SEO.', 'vakanssi' )
		);
	}

	/**
	 * Whether this request is a surface Vakanssi owns the job markup for.
	 *
	 * The archive belongs here as much as the single does. A listing page is
	 * not a job posting, so a JobPosting entity on it is wrong whoever emitted
	 * it, and the guard used to be `is_singular()` alone: attach a Rank Math
	 * schema template or an AIOSEO custom schema to the jobs archive and its
	 * JobPosting sailed straight through. Proven by injecting one piece into
	 * all three vendor graph filters: it survived on `/jobs/` under every SEO
	 * plugin and was removed on both job pages.
	 *
	 * Only top-level JobPosting pieces are removed (see is_job_posting()), so a
	 * legitimate ItemList of roles on the archive is left alone.
	 *
	 * @return bool
	 */
	private function is_job_surface() {
		return is_singular( JobPostType::POST_TYPE ) || is_post_type_archive( JobPostType::POST_TYPE );
	}

	/**
	 * Whether an entity/piece is a JobPosting.
	 *
	 * @param array<string, mixed> $entity Schema entity.
	 * @return bool
	 */
	private function is_job_posting( array $entity ) {
		if ( ! isset( $entity['@type'] ) ) {
			return false;
		}

		$type = $entity['@type'];

		return is_array( $type ) ? in_array( 'JobPosting', $type, true ) : 'JobPosting' === $type;
	}

	/**
	 * Whether a known SEO plugin is active.
	 *
	 * All in One SEO was missing here, and the same blind spot is why its
	 * JobPosting graph was never removed: the plugin was invisible to us in
	 * both places. SEOPress and The SEO Framework are detected too — they have
	 * no JobPosting output of their own today, so nothing strips them, but the
	 * operator still deserves the notice explaining who owns the markup.
	 *
	 * @return bool
	 */
	public function seo_plugin_active() {
		return defined( 'WPSEO_VERSION' )
			|| class_exists( 'RankMath' )
			|| defined( 'RANK_MATH_VERSION' )
			|| defined( 'AIOSEO_VERSION' )
			|| defined( 'SEOPRESS_VERSION' )
			|| defined( 'THE_SEO_FRAMEWORK_VERSION' );
	}
}
