<?php
/**
 * Data policy for a deleted job post.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Audit\AuditLogger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reaps the per-job pipeline data that a deleted job leaves behind.
 *
 * ## The policy, and why
 *
 * Deleting a job post used to cascade nothing at all, so a `wp post delete`
 * left the application, its stage events, its email log, its candidate, and the
 * job's `stages` rows all pointing at a post id that no longer existed.
 *
 * Those leftovers are not one problem, they are two, and they get opposite
 * answers:
 *
 * **Hiring RECORDS are retained.** Applications, candidates, notes, and the
 * email log are the employer's record of a hiring decision — often something
 * they are legally required to keep for a period, and the source of every funnel
 * metric. Deleting a job posting is a content action (the vacancy is filled, the
 * page is tidied away); it is not, and must not silently become, a bulk erasure
 * of the people who applied to it. The List view keeps rendering those rows
 * because the `job_title` snapshot is denormalised onto the application
 * precisely so a record survives its posting. Cascading candidate deletion off a
 * post-trash-empty would be destructive and irreversible with no confirmation
 * step in front of it.
 *
 * That retention is only defensible because the PII in those records still has a
 * lifecycle that does not run through the job: the retention purge selects on
 * `applications.retention_until` and the GDPR eraser selects by candidate email
 * — both job-independent — so a deleted job never strands the email log or the
 * CV outside every cleanup path. (Covered by
 * `JobDeletionReapTest::test_retention_still_reaches_records_whose_job_was_deleted`.)
 *
 * **Per-job pipeline CONFIG is not retained.** The job's `stages` rows and its
 * `stage_events` are pure garbage once nothing references them: no personal
 * data, no reporting value, no UI that can ever reach them again — just rows
 * accumulating forever, one set per job the site ever deleted.
 *
 * So: reap the config, keep the records. The reap is CONDITIONAL — while
 * applications still reference the deleted job, its stages stay, because a
 * retained application resolves its stage name through them and would otherwise
 * render blank. The reaper therefore also runs after each application delete, so
 * the config is collected as soon as the last record referencing it is gone,
 * rather than leaking whenever the job happened to be deleted first.
 *
 * Stage TEMPLATES (`job_id = 0`) are never touched.
 */
final class JobDataReaper {

	/**
	 * @var AuditLogger
	 */
	private $audit;

	/**
	 * Constructor.
	 *
	 * @param AuditLogger|null $audit Audit logger.
	 */
	public function __construct( ?AuditLogger $audit = null ) {
		$this->audit = $audit ? $audit : new AuditLogger();
	}

	/**
	 * Hook registration.
	 *
	 * `after_delete_post`, not `before_delete_post` or `deleted_post`: the reap
	 * decision reads `get_post()` to confirm the job is really gone (rather than
	 * merely trashed), and core fires `deleted_post` BEFORE `clean_post_cache()`
	 * — so at that point `get_post()` still returns the cached post and the reap
	 * would always bail. `after_delete_post` runs once the cache is clean.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'after_delete_post', array( $this, 'on_post_deleted' ), 10, 2 );
		add_action( 'vakanssi/application/deleted', array( $this, 'on_application_deleted' ), 10, 2 );
	}

	/**
	 * A post was permanently deleted.
	 *
	 * @param int           $post_id Post id.
	 * @param \WP_Post|null $post    The deleted post (WP 5.5+).
	 * @return void
	 */
	public function on_post_deleted( $post_id, $post = null ) {
		if ( $post instanceof \WP_Post && JobPostType::POST_TYPE !== $post->post_type ) {
			return;
		}

		$this->reap( (int) $post_id );
	}

	/**
	 * An application was permanently deleted — the job it belonged to may have
	 * been deleted earlier and been left holding its stage config for this row.
	 *
	 * @param int                  $application_id Application id (unused; part of the hook signature).
	 * @param array<string, mixed> $application    The deleted application row.
	 * @return void
	 */
	public function on_application_deleted( $application_id, $application ) {
		unset( $application_id );

		if ( ! is_array( $application ) || empty( $application['job_id'] ) ) {
			return;
		}

		$this->reap( (int) $application['job_id'] );
	}

	/**
	 * Delete a job's pipeline config, but only once nothing can still need it.
	 *
	 * @param int $job_id Job id.
	 * @return bool Whether anything was reaped.
	 */
	public function reap( $job_id ) {
		global $wpdb;

		$job_id = (int) $job_id;

		// job_id 0 is the stage-TEMPLATE bucket shared by every job — never reap it.
		if ( $job_id <= 0 ) {
			return false;
		}

		// The post still exists (e.g. only trashed, or an unrelated delete): the
		// config is live.
		if ( get_post( $job_id ) ) {
			return false;
		}

		// Records still reference the job — keep their stage config resolvable.
		$applications = vakanssi_table( 'applications' );
		$remaining    = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE job_id = %d', array( $applications, $job_id ) )
		);

		if ( $remaining > 0 ) {
			return false;
		}

		$stages = (int) $wpdb->delete( vakanssi_table( 'stages' ), array( 'job_id' => $job_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stages; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
		$events = (int) $wpdb->delete( vakanssi_table( 'stage_events' ), array( 'job_id' => $job_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stage_events; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.

		if ( $stages < 1 && $events < 1 ) {
			return false;
		}

		$this->audit->log(
			'job',
			$job_id,
			'job_pipeline_reaped',
			array(
				'stages'       => $stages,
				'stage_events' => $events,
			)
		);

		return true;
	}
}
