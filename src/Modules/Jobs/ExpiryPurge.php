<?php
/**
 * Purge caches when a job expires by the passage of time.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A job closes in two different ways and only one of them told anyone.
 *
 * When an operator edits or unpublishes a job, `save_post` fires and every page
 * cache on the market purges that URL: WP Rocket, W3TC, LiteSpeed, WP Super
 * Cache and the CDN plugins all hang off that family of hooks. When the job's
 * closing date simply passes, nothing fires at all. The post is untouched, so
 * no hook runs, so no cache is invalidated, and the stale page keeps being
 * served for the whole cache lifespan.
 *
 * Measured with WP Rocket 3.23 against a job whose closing date had passed:
 *
 *   cached  /jobs/qa-role-04/  JobPosting=1  apply form=2  robots: (no noindex)
 *   fresh   /jobs/qa-role-04/  JobPosting=0  apply form=0  robots: noindex
 *                              body: "Closed on ... This position is now closed."
 *   cached  /jobs/            data-vakanssi-jobs="28"   fresh: 27
 *
 * So the closed role stays in Google for Jobs, stays indexable, stays in the
 * listing and its count, and keeps showing an application form. The server side
 * is sound -- a POST from that stale form is rejected and writes nothing -- but
 * the candidate has already typed their details and attached their CV by then.
 *
 * A daily sweep rather than a per-job scheduled event, deliberately.
 * `valid_through` is a DATE, so a job expires at the end of a day, not at a
 * timestamp; one daily pass shortly after midnight closes the window to
 * minutes. It also needs no per-job bookkeeping when a date is edited, retried
 * or cleared, and it covers jobs that were already published before this
 * shipped -- a per-job event would only ever cover jobs saved after it.
 */
class ExpiryPurge {

	/**
	 * Cron hook for the daily sweep.
	 */
	const CRON_HOOK = 'vakanssi/cron/expiry_purge';

	/**
	 * Marks a job whose expiry has already been swept, so a job is purged once
	 * rather than every day for the rest of its life.
	 */
	const META_PURGED = '_vakanssi_job_expiry_purged';

	/**
	 * Option (without the `vakanssi_` prefix) holding the last time the sweep
	 * ran, for the Support Report.
	 *
	 * The only evidence the sweep ever executed. WP-Cron reschedules a recurring
	 * event whether or not its callback ran (or is even registered), so
	 * `wp_next_scheduled()` keeps advancing on a site where this has never
	 * fired. Stamped even when nothing was due, because "ran and found nothing"
	 * and "never ran" are different answers and only one of them is a problem.
	 */
	const LAST_RUN_OPTION = 'cron_last_expiry_purge';

	/**
	 * Jobs purged per run.
	 *
	 * Bounded because an unbounded run over a large site is its own outage, and
	 * chained (see {@see sweep()}) because a bound with no catch-up drains a
	 * backlog one batch per DAY.
	 */
	const BATCH_SIZE = 100;

	/**
	 * Maximum follow-up runs chained after one scheduled sweep. At the default
	 * batch that is 2,000 jobs per day, which is far more than any site we have
	 * measured closes at once, while still bounding a pathological case.
	 */
	const MAX_CHAIN = 20;

	/**
	 * Seconds between chained follow-up runs.
	 */
	const CHAIN_DELAY = MINUTE_IN_SECONDS;

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( self::CRON_HOOK, array( $this, 'sweep' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );

		// A job whose date is edited back into the future can expire again, so
		// clear the marker whenever the job is written.
		add_action( 'save_post_' . JobPostType::POST_TYPE, array( $this, 'clear_marker' ) );
	}

	/**
	 * Schedule the daily sweep, at the next local midnight.
	 *
	 * Midnight because `valid_through` is a date: a job is open through the end
	 * of that day, so the first moment it is closed is the start of the next
	 * one. Running then keeps the stale window to minutes instead of up to a
	 * day.
	 *
	 * @return void
	 */
	public static function ensure_scheduled() {
		if ( wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		// Local midnight expressed as a UTC timestamp, which is what cron wants.
		$next = strtotime( 'tomorrow midnight', current_time( 'timestamp' ) ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- deliberately the site's local day boundary.

		wp_schedule_event( $next, 'daily', self::CRON_HOOK );
	}

	/**
	 * Clear the swept marker when a job is saved.
	 *
	 * @param int $post_id Job id.
	 * @return void
	 */
	public function clear_marker( $post_id ) {
		delete_post_meta( (int) $post_id, self::META_PURGED );
	}

	/**
	 * Purge every job that has expired since the last sweep, continuing while a
	 * backlog remains.
	 *
	 * A site that publishes or imports a batch of roles sharing one closing date
	 * has more expired jobs than one bounded run can take, and a bound with no
	 * catch-up drains that backlog one batch per DAY. Every job still waiting in
	 * it keeps serving a cached open listing with a live application form, which
	 * is the whole harm this class exists to stop. So a full batch queues its own
	 * continuation a minute later and the backlog drains in one chain; a short
	 * batch (the steady state) ends it. Same shape as
	 * {@see \Vakanssi\Modules\Privacy\PrivacyModule::run_purge()}.
	 *
	 * @param int $chain How many follow-ups already ran in this chain. Supplied
	 *                   by the chained event's own argument; 0 for the daily run.
	 * @return int Number of jobs purged by THIS run.
	 */
	public function sweep( $chain = 0 ) {
		vakanssi_update_option( self::LAST_RUN_OPTION, time() );

		/**
		 * Filter how many expired jobs one sweep purges.
		 *
		 * @since 0.33.40
		 *
		 * @param int $size Batch size. Default 100.
		 */
		$batch = max( 1, (int) apply_filters( 'vakanssi/jobs/expiry_batch_size', self::BATCH_SIZE ) );

		$expired = get_posts(
			array(
				'post_type'        => JobPostType::POST_TYPE,
				'post_status'      => 'publish',
				'numberposts'      => $batch,
				'fields'           => 'ids',
				'suppress_filters' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded: numberposts is the sweep batch (default 100, filter vakanssi/jobs/expiry_batch_size) and only ids are fetched; finds published jobs whose closing date has passed and are not yet purged.
				'meta_query'       => array(
					'relation' => 'AND',
					array(
						'key'     => JobFields::META_VALID_THROUGH,
						'value'   => current_time( 'Y-m-d' ),
						'compare' => '<',
					),
					array(
						'key'     => self::META_PURGED,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		foreach ( $expired as $job_id ) {
			$this->purge( (int) $job_id );
		}

		$purged = count( $expired );

		if ( $purged < $batch ) {
			return $purged;
		}

		$next = (int) $chain + 1;
		if ( $next > self::MAX_CHAIN ) {
			return $purged;
		}

		// The argument is what makes this event distinct from the recurring daily
		// one, so a catch-up run can never displace or reschedule the daily sweep.
		// Both Deactivator and uninstall clear it, because they unschedule the
		// HOOK rather than one args signature.
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( $next ) ) ) {
			wp_schedule_single_event( time() + self::CHAIN_DELAY, self::CRON_HOOK, array( $next ) );
		}

		return $purged;
	}

	/**
	 * Invalidate every cache that holds this job, and say so.
	 *
	 * `clean_post_cache()` is the portable lever: it is core's own
	 * post-invalidation entry point and every major page cache hooks it, which
	 * is more than can be said for any single vendor API. It also clears the
	 * object cache for the post, which matters on its own.
	 *
	 * The archive is a second URL with no post behind it, so no core call
	 * reaches it. That is what the action below is for -- a site on a CDN or an
	 * exotic cache hooks it and purges whatever else it needs. Firing it is the
	 * honest thing to do either way: the plugin genuinely cannot reach every
	 * cache, and pretending otherwise would be worse than saying so.
	 *
	 * @param int $job_id Job id.
	 * @return void
	 */
	private function purge( $job_id ) {
		update_post_meta( $job_id, self::META_PURGED, 1 );

		clean_post_cache( $job_id );

		/**
		 * Fires when a job has closed because its closing date passed.
		 *
		 * Unlike an operator closing a job, this happens with no post edit, so
		 * none of the `save_post` hooks a page cache normally listens to fire.
		 * Hook this to purge anything `clean_post_cache()` cannot reach -- a
		 * CDN, a reverse proxy, or the careers archive, which is a URL with no
		 * post behind it.
		 *
		 * @param int $job_id The job that just closed.
		 */
		do_action( 'vakanssi/jobs/expired', $job_id );
	}
}
