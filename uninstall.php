<?php
/**
 * Uninstall handler.
 *
 * Runs when the plugin is deleted from the WordPress admin. Roles, capabilities,
 * scheduled events, options, transients and per-user interface preferences are
 * always removed. Candidate DATA (tables, stored CV files, and the plugin's own
 * metadata on posts and terms) is destroyed ONLY when the site owner opted in
 * via Settings → "Delete all data on uninstall" — off by default, so removing
 * the plugin never silently deletes hiring records. The opt-in never deletes
 * the site's own content; the one page it touches is the careers page the
 * setup wizard created, which goes to the Trash: see
 * {@see vakanssi_uninstall_clean_site()}.
 *
 * None of that happens while ANOTHER copy of Vakanssi is still installed: see
 * the check below. The data belongs to the site, not to one copy's folder.
 *
 * The manifest of what the plugin stores lives in
 * {@see \Vakanssi\Core\Uninstall\Inventory}, which
 * `tests/Integration/UninstallCleanupTest.php` checks against a scan of the
 * source tree, so a newly added option or meta key fails a test rather than
 * leaking onto user sites. The procedures themselves live in
 * `src/Core/Uninstall/procedures.php`; this file declares no functions, so it
 * can run twice in one request (see there).
 *
 * On multisite WordPress runs this file exactly ONCE, in the context of whichever
 * site the delete happened from — so a naive single-site cleanup leaves every
 * other site's candidate PII orphaned in `wp_<id>_vakanssi_*` tables forever
 * (a GDPR problem: the owner believes deleting the plugin removed the data),
 * while the shared storage purge deletes CVs belonging to sites that never opted
 * in. Both activation modes are affected — network-activated AND per-site — so
 * the cleanup iterates every site on the network and honours each site's OWN
 * `purge_on_uninstall` choice.
 *
 * @package Vakanssi
 */

// Exit if not called by WordPress during uninstall.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/*
 * Another copy of Vakanssi is still installed: leave everything alone.
 *
 * A site can hold two copies at once: another build of the plugin installed in
 * its own folder next to `vakanssi/` (and deactivating it), or a folder the
 * owner renamed. All copies share one set of options, roles, capabilities,
 * tables and CV files. Deleting the inactive copy runs THIS file, and cleaning
 * up here would strip the settings, staff roles and capabilities (with the
 * purge opt-in, every candidate record and CV) from the copy that is still in
 * use. So when another copy exists, this returns before touching anything:
 * options, roles, capabilities, scheduled events, transients, user
 * preferences, tables, files and posts. Whichever copy is deleted last finds
 * no other copy and does the full cleanup, honouring the purge opt-in as
 * usual, in whatever order the copies are deleted.
 *
 * "Another copy" is either of:
 *
 * - A copy running in this request (VAKANSSI_PLUGIN_FILE outside this folder)
 *   whose main file still exists: the active copy when the inactive one is
 *   deleted from Plugins. It also covers a copy loaded some other way, such
 *   as from a must-use loader. A running copy whose file is gone was deleted
 *   earlier in this same request (`wp plugin uninstall --deactivate` removes
 *   the active copy first when it is named first), so it no longer counts:
 *   it will not be there on the next request, and counting it left the last
 *   copy skipping the cleanup and the purge for good.
 * - Any other installed plugin whose header says it is Vakanssi: Text Domain
 *   `vakanssi`, OR a Plugin Name that starts with the word "Vakanssi". Either
 *   alone is enough, whatever the folder is called: a false match only leaves
 *   cleanup for later, a missed one destroys data a running copy needs. The
 *   folder name is never used, because folders get renamed.
 *   A plugin whose main file is gone does not count (validate_plugin() checks
 *   the file): WordPress deletes several selected plugins one by one in the
 *   same request, and get_plugins() keeps listing a folder it already removed.
 *
 * This copy is told apart from the others by its own folder, from
 * plugin_basename( __FILE__ ), never by WP_UNINSTALL_PLUGIN: when several
 * plugins are deleted together that constant keeps the FIRST plugin's name
 * (WordPress defines it once per request). uninstall_plugin() registers the
 * plugin's real path before including this file, so a symlinked folder still
 * resolves to its own name.
 *
 * Multisite: plugins are installed once for the whole network, and deleting is
 * a network action. A copy in the network's plugins folder can be used by any
 * site, whether it is network-active, active on one site or not active at all
 * (any site admin may activate it tomorrow), so the same check skips the
 * cleanup of EVERY site and of the network-level leftovers. Looking at which
 * sites have it active would wipe the data a site is about to need.
 *
 * Nothing is recorded when the cleanup is skipped. This runs inside the delete
 * request, which has no screen to show a notice on, and writing an option to
 * report it would leave behind the very kind of row uninstall exists to remove.
 * The visible result is the right one: the copy still installed keeps working
 * with its settings and data. This runs before this copy loads any of its own
 * files: a copy running in this request has already declared the same classes
 * and functions, so loading ours first was itself a fatal.
 *
 * The same holds when this copy goes on to clean up after a running copy that
 * was deleted earlier in the request: that copy's autoloader class, helper
 * functions and any classes it loaded stay declared. So when a main file was
 * loaded in this request (VAKANSSI_PLUGIN_FILE is defined: vakanssi.php
 * declares the autoloader class and the helpers right after its constants,
 * which tests/Unit/DoubleLoadGuardTest.php pins), the autoloader and helpers
 * are not loaded again; this copy only registers its own autoloader. Classes
 * the gone copy had not loaded still come from this copy: its autoloader
 * skips files that are gone (Autoloader::load_class() checks is_readable()),
 * and this copy's autoloader, registered after it, finds them. The loaded
 * copy may also be this one (wp-cli deactivates and uninstalls an active
 * plugin in one request), where loading the same files again was a no-op.
 *
 * Of the copies of THIS version deleted in one request, only the last loads
 * the procedures file: every earlier one returned above, because the last
 * one was still installed. A copy of an older release does not check, and
 * its uninstall.php declares vakanssi_uninstall_current_site() and
 * vakanssi_uninstall_network() itself (every release up to 1.0.1). So the
 * procedures file uses names no release ever declared, and the last copy can
 * clean up after an old copy that ran in the same request without a "Cannot
 * redeclare" fatal (tests/Unit/UninstallLegacyNamesTest.php keeps it so).
 */
$vakanssi_other_copy = '';

if ( defined( 'VAKANSSI_PLUGIN_FILE' ) && is_file( VAKANSSI_PLUGIN_FILE ) && realpath( dirname( VAKANSSI_PLUGIN_FILE ) ) !== realpath( __DIR__ ) ) {
	$vakanssi_other_copy = (string) VAKANSSI_PLUGIN_FILE;
}

if ( '' === $vakanssi_other_copy ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';

	$vakanssi_this_folder = dirname( plugin_basename( __FILE__ ) );

	foreach ( get_plugins() as $vakanssi_basename => $vakanssi_header ) {
		$vakanssi_text_domain = isset( $vakanssi_header['TextDomain'] ) ? strtolower( trim( (string) $vakanssi_header['TextDomain'] ) ) : '';
		$vakanssi_name        = isset( $vakanssi_header['Name'] ) ? trim( (string) $vakanssi_header['Name'] ) : '';

		if ( 'vakanssi' !== $vakanssi_text_domain && 1 !== preg_match( '/^vakanssi\b/i', $vakanssi_name ) ) {
			continue;
		}

		if ( dirname( $vakanssi_basename ) !== $vakanssi_this_folder && ! is_wp_error( validate_plugin( $vakanssi_basename ) ) ) {
			$vakanssi_other_copy = $vakanssi_basename;
			break;
		}
	}
}

if ( '' !== $vakanssi_other_copy ) {
	return;
}

if ( ! defined( 'VAKANSSI_PLUGIN_FILE' ) ) {
	require_once __DIR__ . '/src/Support/Autoloader.php';
	require_once __DIR__ . '/src/Support/helpers.php';
}
( new \Vakanssi\Support\Autoloader( 'Vakanssi\\', __DIR__ . '/src/' ) )->register();
require_once __DIR__ . '/src/Core/Uninstall/procedures.php';

if ( ! is_multisite() ) {
	vakanssi_uninstall_clean_site();
	return;
}

// Multisite: first the leftovers of sites deleted while Vakanssi was not
// loaded (no live site is touched), then EVERY site on EVERY network,
// paginated so a large network does not build one huge array. Each site's own
// purge_on_uninstall setting is honoured inside vakanssi_uninstall_clean_site().
vakanssi_uninstall_purge_deleted_sites();

foreach ( get_networks( array( 'fields' => 'ids' ) ) as $vakanssi_network_id ) {
	$vakanssi_offset = 0;

	do {
		$vakanssi_site_ids = get_sites(
			array(
				'network_id' => $vakanssi_network_id,
				'fields'     => 'ids',
				'number'     => 100,
				'offset'     => $vakanssi_offset,
			)
		);

		$vakanssi_batch_size = count( $vakanssi_site_ids );

		foreach ( $vakanssi_site_ids as $vakanssi_site_id ) {
			switch_to_blog( $vakanssi_site_id );
			vakanssi_uninstall_clean_site();
			restore_current_blog();
		}

		$vakanssi_offset += 100;
	} while ( 100 === $vakanssi_batch_size );
}

vakanssi_uninstall_clean_network();
