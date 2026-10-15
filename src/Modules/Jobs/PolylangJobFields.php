<?php
/**
 * Keep a translated job's own fields intact under Polylang.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two narrow fixes for sites running Polylang. NOT multilingual support.
 *
 * Vakanssi has no multilingual features and this class does not add any: the
 * careers page is still a single page, emails are still sent in one language,
 * and nothing here makes a job aware that a translation of it exists. What it
 * does is stop two silent failures that a site hits by doing something entirely
 * reasonable with a plugin it already had.
 *
 * ONE. A translated job used to inherit no Vakanssi fields at all. Polylang
 * copies only the meta keys it is told about, and nothing told it about any of
 * ours, so a translation had no location, no employment type, no salary, and
 * critically no closing date -- which means it never expired. It stayed in the
 * listing, stayed indexable, stayed in the sitemap and kept accepting
 * applications after the role had closed, and carried no JobPosting data, so it
 * was invisible to Google for Jobs while its original was not. Measured: the
 * translation rendered "Workplace On-site" and nothing else; copying the seven
 * populated meta keys across by hand made the same URL render its full details
 * and emit valid schema, which isolates it to the missing registration alone.
 *
 * TWO. Ticking "Vakanssi Jobs" in Polylang's translated post types leaves every
 * existing job with no language term, and Polylang then returns none of them.
 * The careers page goes empty, the archive goes empty, and every job URL 404s,
 * with nothing on the front end to explain it. That is standard Polylang
 * behaviour for any post type and the recovery is one click in Polylang's own
 * screen, but the blast radius on a careers site is total and silent, so this
 * says so where the operator will see it.
 */
class PolylangJobFields {

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		// Polylang's own filter. Absent, this class costs one add_filter call
		// that never fires, which is why there is no `is_plugin_active` gate.
		add_filter( 'pll_copy_post_metas', array( $this, 'copy_job_meta' ), 10, 2 );

		add_action( 'admin_notices', array( $this, 'languageless_jobs_notice' ) );
	}

	/**
	 * Tell Polylang which job fields belong to a translation.
	 *
	 * Deliberately additive and deliberately unconditional on `$sync`. Polylang
	 * calls this both when creating a translation (a one-time copy) and, when
	 * the site has enabled custom-field synchronisation, to keep fields in step
	 * afterwards. Which of those happens is the site owner's setting to make,
	 * not ours to override, so the keys are declared for both and Polylang
	 * decides.
	 *
	 * @param array<int, string> $keys Meta keys Polylang will carry over.
	 * @param bool               $sync Whether this is the synchronisation pass.
	 * @return array<int, string>
	 */
	public function copy_job_meta( $keys, $sync = false ) {
		unset( $sync );

		if ( ! is_array( $keys ) ) {
			return $keys;
		}

		// JobFields owns the list, because JobDuplicator has to agree with it.
		// The identifier and the expiry-purge marker are excluded there and must
		// stay excluded here: two language variants sharing one identifier is
		// the collision the identifier exists to prevent, and a translation born
		// flagged as already-purged would never have its caches cleared.
		return array_values( array_unique( array_merge( $keys, JobFields::detail_meta_keys() ) ) );
	}

	/**
	 * Warn when jobs exist that Polylang cannot see.
	 *
	 * Only fires in the one state that produces the silent empty site: Polylang
	 * active, jobs translated, and at least one job with no language term.
	 *
	 * @return void
	 */
	public function languageless_jobs_notice() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) || ! $this->jobs_are_translated() ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'vakanssi' ) ) {
			return;
		}

		$count = $this->languageless_job_count();
		if ( $count < 1 ) {
			return;
		}

		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e( 'Vakanssi: your jobs have no language set, so visitors cannot see any of them.', 'vakanssi' ); ?></strong>
			</p>
			<p>
				<?php
				printf(
					/* translators: %d: number of jobs with no language assigned. */
					esc_html( _n( '%d job has no language assigned. Until it does, your open-positions page and careers page show nothing and job links return "not found".', '%d jobs have no language assigned. Until they do, your open-positions page and careers page show nothing and job links return "not found".', $count, 'vakanssi' ) ),
					(int) $count
				);
				?>
			</p>
			<p>
				<?php esc_html_e( 'This happens when jobs are switched on for translation after they were created. Your translation plugin can set them all to your default language in one step, on its own Languages screen.', 'vakanssi' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Whether jobs are a translated post type right now.
	 *
	 * @return bool
	 */
	private function jobs_are_translated() {
		return function_exists( 'pll_is_translated_post_type' ) && pll_is_translated_post_type( JobPostType::POST_TYPE );
	}

	/**
	 * How many published jobs carry no language term.
	 *
	 * Counted directly rather than through WP_Query, because Polylang filters
	 * WP_Query by language, which is precisely what hides these rows: asking
	 * the query for them returns none and the notice would never fire.
	 *
	 * @return int
	 */
	private function languageless_job_count() {
		global $wpdb;

		$cached = wp_cache_get( 'vakanssi_languageless_jobs', 'vakanssi' );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counts published jobs with no term in Polylang's language taxonomy; in SQL because Polylang adds the current language to WP_Query for translated post types, which would hide exactly these rows; cached for a minute with wp_cache_set() below.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i p
				 WHERE p.post_type = %s AND p.post_status = 'publish'
				 AND NOT EXISTS (
					SELECT 1 FROM %i tr
					INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
					WHERE tr.object_id = p.ID AND tt.taxonomy = 'language'
				 )",
				array( $wpdb->posts, JobPostType::POST_TYPE, $wpdb->term_relationships, $wpdb->term_taxonomy )
			)
		);

		wp_cache_set( 'vakanssi_languageless_jobs', $count, 'vakanssi', MINUTE_IN_SECONDS );

		return $count;
	}
}
