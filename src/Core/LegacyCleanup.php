<?php
/**
 * One-time upgrade cleanup of pre-vakanssi legacy cron events and orphan rows.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core;

use Vakanssi\Audit\AuditLogger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sweeps two kinds of debris an existing install can be carrying:
 *
 *  - cron events scheduled under a hook name retired by the plugin's rename
 *    history (WP ATS -> HirePress -> Vakanssi). Deactivation only ever clears
 *    the CURRENT hook name (see {@see Deactivator::deactivate()}), so an
 *    install that auto-updated across a rename without ever deactivating
 *    keeps re-scheduling an event nothing listens to anymore.
 *  - application_meta / emails rows whose owning application row is gone.
 *    ApplicationService::delete() has cascaded both tables for as long as it
 *    has existed, but rows written by an older/alternate hard-delete path can
 *    predate that cascade and are left orphaned holding personal data (a
 *    cover letter, a sent-message log) with no application to anonymise or
 *    erase them through.
 *
 * Hooked on `vakanssi/upgraded` — see {@see \Vakanssi\Modules\Core\CoreModule::boot()}.
 * Both repairs are idempotent: a clean install, or a second run, touches nothing.
 */
class LegacyCleanup {

	/**
	 * Cron hook names retired across the plugin's naming history. Harmless to
	 * clear on every upgrade even when never scheduled under the current name
	 * — {@see wp_unschedule_hook()} is a silent no-op in that case.
	 *
	 * @var string[]
	 */
	const LEGACY_CRON_HOOKS = array(
		'wpats/cron/retention_purge',     // Pre-HirePress (WP ATS) name.
		'hirepress/cron/retention_purge', // Pre-Vakanssi (HirePress) name.
		'hirepress/cron/webhook_cleanup',
		'hirepress/cron/webhook_retry',
	);

	/**
	 * Orphan-prone child tables, keyed by their `application_id` foreign
	 * column. Both can hold personal data (a cover letter, a sent-message
	 * log) that must not survive an application whose row is gone.
	 *
	 * @var array<string, string>
	 */
	const ORPHAN_TABLES = array(
		'application_meta' => 'application_id',
		'emails'           => 'application_id',
	);

	/**
	 * Option flag (without the `vakanssi_` prefix) marking the orphan sweep
	 * done, so a re-fired `vakanssi/upgraded` costs one option read instead of
	 * two LEFT JOINs over the two largest child tables. Set only after the
	 * work returns, never before it.
	 */
	const ORPHAN_FLAG = 'legacy_orphans_purged';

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
	 * Unschedule every legacy cron event by hook name.
	 *
	 * @return void
	 */
	public function clear_legacy_cron() {
		foreach ( self::LEGACY_CRON_HOOKS as $hook ) {
			// wp_unschedule_hook(), not wp_clear_scheduled_hook(): the latter
			// clears only the no-argument signature, and the retention purge has
			// chained itself with `array( $chain )` since long before the rename.
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Run the orphan sweep once per install, then never again.
	 *
	 * This is what `vakanssi/upgraded` calls. The hook can now fire more than
	 * once for the same upgrade — {@see \Vakanssi\Core\Plugin::maybe_upgrade()}
	 * records the new version only after every callback has returned, so an
	 * interrupted upgrade re-fires the whole chain on the next request. Skipping
	 * work already finished is what keeps that retry cheap and lets the
	 * callbacks that had not run yet get their turn.
	 *
	 * The flag is written after {@see purge_orphan_rows()} returns, so an
	 * interrupted sweep is retried rather than recorded as done. Re-running it
	 * is harmless anyway (idempotent); the flag is a cost guard, not a
	 * correctness one.
	 *
	 * @return int Orphan rows removed by this call (0 when already done).
	 */
	public function purge_orphan_rows_once() {
		if ( vakanssi_option( self::ORPHAN_FLAG ) ) {
			return 0;
		}

		$purged = $this->purge_orphan_rows();

		vakanssi_update_option( self::ORPHAN_FLAG, true );

		return $purged;
	}

	/**
	 * Delete application_meta/emails rows whose application no longer exists.
	 *
	 * `application_id = 0` is a legitimate, intentionally-unbound state for
	 * both tables (e.g. Mailer::send()'s "not application-bound" system/test
	 * emails) — excluded from the sweep, since no `applications` row ever has
	 * id 0 and a naive LEFT JOIN would otherwise treat every such row as
	 * orphaned. Only a POSITIVE application_id with no matching row counts.
	 *
	 * @return int Total orphan rows removed (0 when clean).
	 */
	public function purge_orphan_rows() {
		global $wpdb;

		$apps  = vakanssi_table( 'applications' );
		$total = 0;

		foreach ( self::ORPHAN_TABLES as $table => $fk ) {
			$full = vakanssi_table( $table );

			// Every identifier is bound: both tables, and the foreign-key column
			// after its literal `t.` alias, once per use.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-time orphan sweep of custom tables vakanssi_application_meta and vakanssi_emails against vakanssi_applications; no WordPress API reads or writes plugin tables, and the count gates the DELETE in the same pass, so it is not cached.
			$count = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(t.id) FROM %i t LEFT JOIN %i a ON t.%i = a.id WHERE t.%i > 0 AND a.id IS NULL', $full, $apps, $fk, $fk )
			);

			if ( $count > 0 ) {
				$wpdb->query(
					$wpdb->prepare( 'DELETE t FROM %i t LEFT JOIN %i a ON t.%i = a.id WHERE t.%i > 0 AND a.id IS NULL', $full, $apps, $fk, $fk )
				);
				$this->audit->log(
					'system',
					0,
					'orphan_rows_purged',
					array(
						'table' => $table,
						'count' => $count,
					)
				);
				$total += $count;
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery
		}

		return $total;
	}
}
