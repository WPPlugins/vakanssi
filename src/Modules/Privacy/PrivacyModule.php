<?php
/**
 * Privacy & data retention module.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Privacy;

use Vakanssi\Core\Container;
use Vakanssi\Core\Modules\AbstractModule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Personal-data export and erasure through WordPress core's privacy tools, plus
 * the scheduled retention purge that anonymises candidate data past its
 * retention deadline.
 */
final class PrivacyModule extends AbstractModule {

	/**
	 * Cron hook for the daily retention purge.
	 */
	const CRON_HOOK = 'vakanssi/cron/retention_purge';

	/**
	 * Transient key throttling the opportunistic fallback purge to once an hour.
	 */
	const FALLBACK_LOCK = 'vakanssi_purge_fallback_lock';

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'privacy';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Privacy & Data Retention', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return __( 'Personal data export and erasure, plus scheduled data-retention purging.', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies() {
		return array( 'core' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Pinned on, like `core` and `jobs`.
	 *
	 * This module is the whole of the plugin's GDPR answer: the personal-data
	 * exporter, the eraser, and the retention purge that deletes CV files when
	 * their window expires. Switching it off registered none of them, so a
	 * plugin whose entire job is storing CVs quietly stopped honouring data
	 * subject requests and stopped deleting anything, with no error and nothing
	 * on screen except a Site Health row nobody had reason to open.
	 *
	 * There is no legitimate reason to want that. Every other lever an operator
	 * might actually want (how long to keep applications, what a candidate's
	 * export contains) is a setting, not this switch. So the switch goes, which
	 * deletes the failure mode rather than warning about it.
	 */
	public function is_togglable() {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( Container $container ) {
		( new PrivacyExporter() )->register();
		( new PrivacyEraser() )->register();
		( new MentionRedaction() )->register();

		add_action( self::CRON_HOOK, array( $this, 'run_purge' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
		add_action( 'admin_init', array( $this, 'maybe_run_fallback' ), 20 );
		add_action( 'vakanssi/upgraded', array( $this, 'repair_missing_deadlines' ) );
	}

	/**
	 * Upgrade-time repair: assign the configured retention window to
	 * applications that predate every creation path setting a deadline.
	 * Idempotent — see {@see RetentionService::repair_missing_deadlines()}.
	 *
	 * @return void
	 */
	public function repair_missing_deadlines() {
		( new RetentionService() )->repair_missing_deadlines();
	}

	/**
	 * Applications anonymised per purge run.
	 *
	 * Bounded on purpose: a purge does per-row filesystem deletes inside a
	 * transaction, and an unbounded cron run is its own outage.
	 */
	const BATCH_SIZE = 200;

	/**
	 * Maximum follow-up runs chained after one scheduled purge.
	 *
	 * At the default batch that is 20,000 applications per daily run — enough
	 * to drain the largest backlog we measured in a day, while still bounding a
	 * pathological case (e.g. a row whose cascade fails every time keeps its
	 * batch full forever) to a finite amount of work.
	 */
	const MAX_CHAIN = 100;

	/**
	 * Seconds between chained follow-up runs.
	 */
	const CHAIN_DELAY = MINUTE_IN_SECONDS;

	/**
	 * Run the retention purge, continuing while a backlog remains.
	 *
	 * The purge used to process at most one 200-row batch a day with no
	 * catch-up, so a site that enabled retention after accumulating data never
	 * caught up: a measured 20,000-application backlog needed 99+ days, all of
	 * it spent holding candidate data past its GDPR deadline. A full batch now
	 * queues its own continuation a minute later, so the backlog drains in one
	 * chain; a short batch (the steady state) ends it.
	 *
	 * @param int $chain How many follow-ups already ran in this chain.
	 * @return void
	 */
	public function run_purge( $chain = 0 ) {
		/**
		 * Filter how many applications one retention purge run anonymises.
		 *
		 * @param int $size Batch size. Default 200.
		 */
		$batch = max( 1, (int) apply_filters( 'vakanssi/retention/batch_size', self::BATCH_SIZE ) );

		$processed = (int) ( new RetentionService() )->purge( $batch );
		vakanssi_update_option( 'cron_last_purge', time() );

		if ( $processed < $batch ) {
			return;
		}

		/**
		 * Filter the maximum number of chained catch-up purge runs.
		 *
		 * @param int $max Chain ceiling. Default 100.
		 */
		$max_chain = max( 0, (int) apply_filters( 'vakanssi/retention/max_chain', self::MAX_CHAIN ) );

		$next = (int) $chain + 1;
		if ( $next > $max_chain ) {
			return;
		}

		// Args make this event distinct from the recurring daily one, so the
		// catch-up chain can never displace or reschedule the daily purge.
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( $next ) ) ) {
			wp_schedule_single_event( time() + self::CHAIN_DELAY, self::CRON_HOOK, array( $next ) );
		}
	}

	/**
	 * Opportunistic fallback purge for sites where WP-Cron never fires.
	 *
	 * If the scheduled retention event is overdue by more than an hour, WP-Cron
	 * is not running it (DISABLE_WP_CRON without a system cron, a zero-traffic
	 * site, or bot protection challenging loopbacks), so candidate data would sit
	 * past its GDPR deadline. On an admin request we substitute for the missed
	 * run, throttled to at most once an hour. We do not reschedule the event, so
	 * while WP-Cron stays dead the fallback keeps covering each hour; it goes
	 * dormant the instant real cron fires and advances the schedule. Site Health
	 * still flags the dead cron — this is a safety net, not a substitute.
	 *
	 * @return void
	 */
	public function maybe_run_fallback() {
		if ( get_transient( self::FALLBACK_LOCK ) ) {
			return;
		}

		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( ! $next || $next >= time() - HOUR_IN_SECONDS ) {
			return;
		}

		set_transient( self::FALLBACK_LOCK, 1, HOUR_IN_SECONDS );

		try {
			$this->run_purge();
		} catch ( \Throwable $e ) {
			// A purge failure must not white-screen the admin page that happened
			// to trigger the fallback (the real cron path fails silently in a
			// detached request). The lock throttles retries, and a stale
			// cron_last_purge keeps Site Health flagging the underlying problem.
			unset( $e );
		}
	}

	/**
	 * Ensure the daily purge is scheduled (self-heals if missing).
	 *
	 * @return void
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}
}
