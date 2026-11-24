<?php
/**
 * Deactivation handler.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs on plugin deactivation.
 *
 * Deliberately non-destructive: it clears scheduled events and flushes rewrite
 * rules but never touches candidate data, tables, roles, or settings. Data
 * removal happens only via uninstall, and only when the admin opts in.
 */
final class Deactivator {

	/**
	 * The recurring event hooks cleared on deactivation, in one list so it
	 * serves both the single-site and the per-site network path. Clearing a
	 * hook that has nothing scheduled does nothing.
	 */
	const CRON_HOOKS = array(
		'vakanssi/cron/retention_purge',
		'vakanssi/cron/webhook_cleanup',
		'vakanssi/cron/webhook_retry',
		'vakanssi/cron/expiry_purge',
		// Deletes ATS-import uploads untouched for 7 days (AtsStore::CRON_HOOK).
		'vakanssi/cron/ats_import_cleanup',
	);

	/**
	 * Perform deactivation.
	 *
	 * @param bool $network_wide Whether the plugin is being deactivated across a
	 *                           whole network. WordPress passes this to the
	 *                           deactivation hook; the closure in vakanssi.php
	 *                           used to drop it, which is why cron survived.
	 * @return void
	 */
	public function deactivate( $network_wide = false ) {
		$this->clear_cron();
		self::purge_pending_imports();

		// Deactivation fires ONCE, in the network-admin context, so clearing cron
		// there leaves every other site of the network still scheduling
		// vakanssi/cron/* for a plugin that is gone. Inert (WordPress skips a hook
		// with no callback) but it accumulates, and it is the exact mirror of the
		// activation gap that left subsites unprovisioned.
		//
		// Bounded by wp_is_large_network(): core's own threshold for "do not walk
		// every site in one request". On a network past it the orphans stay, which
		// is the right trade against timing out a deactivation.
		if ( $network_wide && is_multisite() && ! wp_is_large_network() ) {
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $sites as $site_id ) {
				if ( get_current_blog_id() === (int) $site_id ) {
					continue;
				}
				switch_to_blog( (int) $site_id );
				$this->clear_cron();
				self::purge_pending_imports();
				restore_current_blog();
			}
		}

		// Rewrite rules will be re-registered on next activation / CPT registration.
		// Deliberately NOT run per site above: it is the expensive half, and rules
		// regenerate on the next request anyway.
		flush_rewrite_rules();

		/**
		 * Fires at the end of deactivation.
		 */
		do_action( 'vakanssi/deactivated' );
	}

	/**
	 * Delete this site's pending ATS-import uploads and reports. They are
	 * candidate data kept only while an import is under way; with the
	 * plugin off nothing would ever finish or clean them up. A storage
	 * failure must not stop the deactivation.
	 *
	 * @return void
	 */
	private static function purge_pending_imports() {
		try {
			\Vakanssi\Modules\Import\Ats\AtsStore::purge_all();
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Unschedule this site's plugin cron events.
	 *
	 * `wp_unschedule_hook()` rather than a `wp_next_scheduled()` loop, because a
	 * hook holds a separate event per ARGUMENT signature and that loop could only
	 * ever see one of them. WordPress keys a scheduled event by
	 * `md5( serialize( $args ) )`, and `wp_next_scheduled( $hook )` passes no
	 * args — so the retention purge's catch-up chain, which schedules itself as
	 * `array( $chain )` precisely so it cannot displace the daily event, was
	 * invisible to this sweep and survived deactivation. The expiry sweep now
	 * chains the same way. This clears every signature, plus the duplicate
	 * instances the old loop was written for.
	 *
	 * @return void
	 */
	private function clear_cron() {
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}
}
