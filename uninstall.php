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
 * {@see vakanssi_uninstall_current_site()}.
 *
 * The manifest of what the plugin stores lives in
 * {@see \Vakanssi\Core\Uninstall\Inventory}, which
 * `tests/Integration/UninstallCleanupTest.php` checks against a scan of the
 * source tree, so a newly added option or meta key fails a test rather than
 * leaking onto user sites.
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

require_once __DIR__ . '/src/Support/Autoloader.php';
( new \Vakanssi\Support\Autoloader( 'Vakanssi\\', __DIR__ . '/src/' ) )->register();
require_once __DIR__ . '/src/Support/helpers.php';

/**
 * Remove everything this plugin owns on the CURRENT site.
 *
 * Safe to call repeatedly and safe to call inside switch_to_blog().
 *
 * ## What `purge_on_uninstall` covers, and what it deliberately does not
 *
 * The opt-in means "delete everything Vakanssi owns". That is candidate and
 * application records, the stored CV files, and the plugin's own metadata on
 * WordPress objects (the `_vakanssi_*` job fields, the location terms' country
 * codes).
 *
 * It does NOT delete the site's own WordPress content. Job posts stay
 * published, and the `vakanssi_department` / `vakanssi_location` terms stay in
 * place. The single exception is a page the plugin itself created: the careers
 * page the setup wizard made (its `_vakanssi_created_page` mark holds its own
 * ID) moves to the Trash, where it can still be restored. A careers page the
 * owner picked from their own pages carries no mark, and a duplicate of the
 * wizard's page carries a copied mark naming another ID; neither is touched.
 * Jobs are
 * ordinary posts: linked from menus, embedded in pages, indexed by search
 * engines, and there is no undo for deleting them. A settings checkbox is not
 * informed consent for removing a customer's published pages, and job listings
 * hold no candidate PII, so deleting them serves none of the reason the opt-in
 * exists. Everything Vakanssi-owned goes; the site's own content is left for
 * the site owner to remove deliberately, the same way any other content is.
 *
 * Plugin bookkeeping with no user value at all — options, transients, user
 * interface preferences, scheduled events, roles and capabilities — is removed
 * unconditionally, whether or not the purge opt-in is set.
 *
 * @return void
 */
function vakanssi_uninstall_current_site() {
	global $wpdb;

	// Remove custom roles and strip the plugin's capabilities from administrators.
	// Under switch_to_blog() this operates on the switched site's role option,
	// because WP_Roles re-reads its option for the current site after a switch.
	( new \Vakanssi\Security\Roles( new \Vakanssi\Security\Capabilities() ) )->uninstall();

	// Unschedule this site's recurring events. Deactivation normally clears
	// these and WordPress deactivates before it deletes, but uninstall must not
	// rely on that: Deactivator deliberately skips walking every site of a large
	// network, and delete_plugins() also runs against a plugin that was already
	// inactive. An orphan schedule is inert (no callback is registered once the
	// files are gone) but it stays in the cron array forever.
	//
	// wp_unschedule_hook() because a hook holds a separate event per ARGUMENT
	// signature: the retention and expiry catch-up chains schedule themselves as
	// `array( $chain )`, which `wp_next_scheduled( $hook )` cannot see at all
	// (WordPress keys events by md5(serialize($args))). The loop this replaces
	// walked straight past every one of them. Same fix, same reason, as
	// Deactivator::clear_cron().
	foreach ( \Vakanssi\Core\Uninstall\Inventory::cron_hooks() as $vakanssi_cron_hook ) {
		wp_unschedule_hook( $vakanssi_cron_hook );
	}

	// Determine whether THIS site's owner opted into a full data purge. Each site
	// on a network decides for itself; one site's opt-in must never destroy
	// another site's candidate records or CVs.
	$settings = (array) get_option( 'vakanssi_settings', array() );

	if ( ! empty( $settings['purge_on_uninstall'] ) ) {
		// Recursively delete the protected storage directory. The deletion is hardened
		// inside ProtectedStorage (ownership sentinel + realpath/root containment +
		// symlink rejection) so a hostile base_dir filter can't target an arbitrary
		// directory. On multisite base_dir() is this site's own `site-<id>` folder,
		// so only this site's CVs are removed. It also deletes this site's CVs in
		// a previous storage folder (the location changed), file by file from the
		// names in the files table, so it runs BEFORE the tables are dropped.
		// A storage failure must never stop the tables (candidate records)
		// from being dropped below.
		try {
			( new \Vakanssi\Security\ProtectedStorage() )->delete_storage();
		} catch ( \Throwable $vakanssi_storage_error ) {
			unset( $vakanssi_storage_error );
		}

		// Drop this site's custom tables.
		( new \Vakanssi\Database\Migrator() )->drop_all();

		// The one piece of content the purge removes: the careers page the
		// setup wizard created for this site, whose _vakanssi_created_page mark
		// holds its own ID. It goes to the Trash, where the owner can still
		// restore it. A page the owner picked from their own pages has no mark,
		// and a duplicate of the wizard's page carries a copied mark naming
		// another ID; neither is touched. Read before the meta sweep below
		// removes the mark.
		$vakanssi_careers_page = (int) vakanssi_option( 'careers_page_id', 0 );
		if ( $vakanssi_careers_page > 0
			&& 'page' === get_post_type( $vakanssi_careers_page )
			&& (string) get_post_meta( $vakanssi_careers_page, \Vakanssi\Core\Uninstall\Inventory::CREATED_PAGE_META, true ) === (string) $vakanssi_careers_page ) {
			wp_trash_post( $vakanssi_careers_page );
		}

		// The plugin's metadata on the site's own objects: every `_vakanssi_*`
		// job field (salary, location, closing date, the hiring manager's
		// notification address, any per-job question set, the importer's
		// provenance markers) and the country code on location terms. The posts
		// and terms themselves are content and stay; see the note above.
		//
		// Keys are collected first and deleted through delete_metadata(), not
		// with one prefix DELETE, so an external object cache drops its cached
		// copies too. A bare SQL delete leaves a persistent cache serving meta
		// for rows that no longer exist.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall-time cleanup of dynamically named post meta.
		$vakanssi_post_meta_keys = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s',
				$wpdb->postmeta,
				$wpdb->esc_like( \Vakanssi\Core\Uninstall\Inventory::post_meta_prefix() ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		foreach ( $vakanssi_post_meta_keys as $vakanssi_meta_key ) {
			delete_metadata( 'post', 0, $vakanssi_meta_key, '', true );
		}

		foreach ( \Vakanssi\Core\Uninstall\Inventory::term_meta_keys() as $vakanssi_meta_key ) {
			delete_metadata( 'term', 0, $vakanssi_meta_key, '', true );
		}
	}

	// Per-user interface state: the plugin's own saved views and dismissed
	// notices, plus the screen state WordPress core created for the job post
	// type (collapsed meta boxes, editor layout, hidden list columns). Removed
	// unconditionally — it is preference cruft with no content value, and it
	// survived every previous uninstall.
	//
	// User meta is a GLOBAL table, but the blog-prefixed spellings that
	// update_user_option() writes are per site, so this runs inside the per-site
	// walk. Deleting a key that is already gone is a no-op, so repeating the
	// unprefixed sweep once per site is harmless.
	$vakanssi_user_meta_keys = \Vakanssi\Core\Uninstall\Inventory::user_meta_keys();

	foreach ( \Vakanssi\Core\Uninstall\Inventory::post_type_screen_meta_keys() as $vakanssi_screen_key ) {
		$vakanssi_user_meta_keys[] = $vakanssi_screen_key;
		$vakanssi_user_meta_keys[] = $wpdb->get_blog_prefix() . $vakanssi_screen_key;
	}

	foreach ( array_unique( $vakanssi_user_meta_keys ) as $vakanssi_meta_key ) {
		delete_metadata( 'user', 0, $vakanssi_meta_key, '', true );
	}

	// Always remove the plugin's own options. The list (and the dynamic-name
	// prefixes below) live in Inventory so this file and the test that polices
	// it read from one place; see that class for why they are literals.
	foreach ( \Vakanssi\Core\Uninstall\Inventory::options() as $option ) {
		delete_option( $option );
	}

	foreach ( \Vakanssi\Core\Uninstall\Inventory::option_prefixes() as $prefix ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall-time cleanup of dynamically named options.
		$prefixed = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		foreach ( $prefixed as $option ) {
			delete_option( $option );
		}
	}

	// Transients. The public apply intake's rate limiter keys its transients by a
	// hash of the client IP (`vakanssi_intake_<md5>`, `vakanssi_intake_att_<md5>`,
	// plus the global `vakanssi_intake_burst` — see Modules\Intake\SpamGuard), so no
	// named list can ever reach them and a real uninstall left them behind along
	// with their `_timeout_` twins. They are option rows, but must be removed via
	// delete_transient() so an external object cache drops its cached copy too —
	// the timeout twin goes with them.
	//
	// SITE transients are deliberately NOT handled here: on multisite they live in
	// `wp_sitemeta`, not in any site's options table, so a per-site sweep can never
	// reach them. {@see vakanssi_uninstall_network()}.
	$row_prefix = '_transient_';

	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall-time cleanup of dynamically named transients.
	$transient_rows = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT option_name FROM %i WHERE option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( $row_prefix . 'vakanssi_' ) . '%'
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery

	foreach ( $transient_rows as $row ) {
		delete_transient( substr( $row, strlen( $row_prefix ) ) );
	}

	// Timeout rows whose value row was already gone (an expired transient leaves
	// the pair only partly cleaned) are not reachable through the deleter above,
	// so sweep the leftovers directly.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall-time cleanup of dynamically named transients.
	$timeout_rows = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT option_name FROM %i WHERE option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( $row_prefix . 'timeout_vakanssi_' ) . '%'
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery

	foreach ( $timeout_rows as $row ) {
		delete_option( $row );
	}

	// On single-site installs site transients ARE option rows, so the same sweep
	// applies. On multisite they are handled once at network level instead.
	if ( ! is_multisite() ) {
		$site_prefix = '_site_transient_';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall-time cleanup of dynamically named transients.
		$site_rows     = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( $site_prefix . 'vakanssi_' ) . '%'
			)
		);
		$site_timeouts = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( $site_prefix . 'timeout_vakanssi_' ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		foreach ( $site_rows as $row ) {
			delete_site_transient( substr( $row, strlen( $site_prefix ) ) );
		}
		foreach ( $site_timeouts as $row ) {
			delete_option( $row );
		}
	}
}

/**
 * Remove the network-level leftovers that no per-site sweep can reach.
 *
 * On multisite `set_site_transient()` writes to `wp_sitemeta`, so the previous
 * `wp_options`-only sweep never removed them.
 *
 * @return void
 */
function vakanssi_uninstall_network() {
	global $wpdb;

	$prefix = '_site_transient_';

	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall-time cleanup of dynamically named network transients.
	$rows = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT meta_key FROM %i WHERE site_id = %d AND meta_key LIKE %s',
			$wpdb->sitemeta,
			get_current_network_id(),
			$wpdb->esc_like( $prefix . 'vakanssi_' ) . '%'
		)
	);

	$timeouts = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT meta_key FROM %i WHERE site_id = %d AND meta_key LIKE %s',
			$wpdb->sitemeta,
			get_current_network_id(),
			$wpdb->esc_like( $prefix . 'timeout_vakanssi_' ) . '%'
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery

	foreach ( $rows as $row ) {
		delete_site_transient( substr( $row, strlen( $prefix ) ) );
	}

	// Timeout twins whose value row was already gone.
	foreach ( $timeouts as $row ) {
		delete_site_option( $row );
	}
}

if ( ! is_multisite() ) {
	vakanssi_uninstall_current_site();
	return;
}

// Multisite: clean EVERY site on EVERY network, paginated so a large network
// does not build one huge array. Each site's own purge_on_uninstall setting is
// honoured inside vakanssi_uninstall_current_site().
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
			vakanssi_uninstall_current_site();
			restore_current_blog();
		}

		$vakanssi_offset += 100;
	} while ( 100 === $vakanssi_batch_size );
}

vakanssi_uninstall_network();
