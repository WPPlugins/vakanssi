<?php
/**
 * The uninstall procedures uninstall.php runs once it has decided to clean up.
 *
 * They live here, not in uninstall.php, because PHP declares every top-level
 * function of a file the moment the file is included, before any of its code
 * runs. uninstall.php can run twice in one request (two Vakanssi copies
 * deleted together, see its header), and a second include of a file that
 * declares these functions is a "Cannot redeclare" fatal before its first
 * line, so before its other-copy check could even look. Loaded with
 * require_once only after that check has passed, they are declared once.
 *
 * The names are new in 1.1.0 on purpose. Every release up to 1.0.1 declared
 * vakanssi_uninstall_current_site() and vakanssi_uninstall_network() in its
 * own uninstall.php, which runs with no other-copy check. When an old copy is
 * deleted in the same request before this one, those names are taken, so
 * functions under them here fataled. Never reuse those two names.
 *
 * @package Vakanssi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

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
 * unconditionally, whether or not the purge opt-in is set. The one exception:
 * an opted-in purge skipped for an invalid storage location keeps the options
 * and the roles and capabilities with the data ({@see vakanssi_uninstall_purges_data()}).
 *
 * @return void
 */
function vakanssi_uninstall_clean_site() {
	global $wpdb;

	// An opted-in purge skipped for an invalid storage location keeps
	// everything a reinstall needs: the data, the options and the roles
	// ({@see vakanssi_uninstall_purges_data()}). The roles go with the
	// options: a reinstalled subsite that never runs activation re-adds them
	// only when vakanssi_roles_version changed, and that option is kept.
	$vakanssi_keep = vakanssi_uninstall_purge_skipped();

	// Remove custom roles and strip the plugin's capabilities from administrators.
	// Under switch_to_blog() this operates on the switched site's role option,
	// because WP_Roles re-reads its option for the current site after a switch.
	if ( ! $vakanssi_keep ) {
		( new \Vakanssi\Security\Roles( new \Vakanssi\Security\Capabilities() ) )->uninstall();
	}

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

	// An unfinished or finished ATS candidate import keeps the uploaded CSV
	// and its report in protected storage, named only by a per-user state
	// option. Both are candidate data with no use after the plugin is gone,
	// so they go whether or not the purge opt-in is set, and BEFORE the
	// option sweep below deletes the states that name them. Without the
	// opt-in nothing else ever deletes files from storage, so these would
	// outlive the plugin untracked. A storage failure must not stop the rest.
	try {
		if ( class_exists( 'Vakanssi\\Modules\\Import\\Ats\\AtsStore' ) ) {
			\Vakanssi\Modules\Import\Ats\AtsStore::purge_all();
		}
	} catch ( \Throwable $vakanssi_ats_error ) {
		unset( $vakanssi_ats_error );
	}

	// Determine whether THIS site's owner opted into a full data purge. Each site
	// on a network decides for itself; one site's opt-in must never destroy
	// another site's candidate records or CVs.
	$vakanssi_purge = vakanssi_uninstall_purges_data();

	if ( $vakanssi_purge ) {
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

	// Remove the plugin's own options. The list (and the dynamic-name
	// prefixes below) live in Inventory so this file and the test that polices
	// it read from one place; see that class for why they are literals.
	// Kept only when the purge was opted into but skipped for an invalid
	// storage location (vakanssi_uninstall_purges_data()), so a reinstall
	// finds the settings, including the opt-in, with the records and files.
	$vakanssi_options = $vakanssi_keep ? array() : \Vakanssi\Core\Uninstall\Inventory::options();
	foreach ( $vakanssi_options as $option ) {
		delete_option( $option );
	}

	foreach ( $vakanssi_options ? \Vakanssi\Core\Uninstall\Inventory::option_prefixes() : array() as $prefix ) {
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
	// reach them. {@see vakanssi_uninstall_clean_network()}.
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
 * Whether THIS site's uninstall deletes its data: the owner opted into the
 * purge and the storage location is valid.
 *
 * With an invalid location ({@see \Vakanssi\Security\ProtectedStorage::has_valid_location()},
 * e.g. a relative VAKANSSI_STORAGE_DIR) no folder is searched, so the purge
 * would delete no CV while dropping the tables, the only record of where the
 * CVs are. The data reset refuses in the same state. Uninstall cannot show a
 * notice, so it keeps the tables, options and files instead.
 *
 * @return bool
 */
function vakanssi_uninstall_purges_data() {
	$settings = (array) get_option( 'vakanssi_settings', array() );
	if ( empty( $settings['purge_on_uninstall'] ) ) {
		return false;
	}

	// A storage error never stops the purge (as around delete_storage() in
	// vakanssi_uninstall_clean_site()): only a location known to be invalid
	// skips it.
	try {
		return ( new \Vakanssi\Security\ProtectedStorage() )->has_valid_location();
	} catch ( \Throwable $vakanssi_location_error ) {
		unset( $vakanssi_location_error );
		return true;
	}
}

/**
 * Whether THIS site's owner opted into the purge but it is skipped for an
 * invalid storage location ({@see vakanssi_uninstall_purges_data()}).
 *
 * @return bool
 */
function vakanssi_uninstall_purge_skipped() {
	$settings = (array) get_option( 'vakanssi_settings', array() );

	return ! empty( $settings['purge_on_uninstall'] ) && ! vakanssi_uninstall_purges_data();
}

/**
 * Remove what sites deleted while Vakanssi was not loaded left behind: their
 * CV folders and their plugin tables ({@see \Vakanssi\Core\Multisite::purge_all_orphaned_sites()}).
 *
 * Runs in the network uninstall before the per-site walk, while the current
 * site still remembers its earlier storage folders. Every deleted site found,
 * with no bound and no lock, and nothing recorded: no audit row, no result.
 * Only ids with no site row and no options table are touched, so every live
 * site's data and its own purge_on_uninstall choice are left exactly as
 * before. A files table kept because CVs may still be on disk stays (nothing
 * is left to show it once the plugin is gone). A failure must never stop the
 * uninstall.
 *
 * @return void
 */
function vakanssi_uninstall_purge_deleted_sites() {
	try {
		( new \Vakanssi\Core\Multisite() )->purge_all_orphaned_sites();
	} catch ( \Throwable $vakanssi_purge_error ) {
		unset( $vakanssi_purge_error );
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
function vakanssi_uninstall_clean_network() {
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
