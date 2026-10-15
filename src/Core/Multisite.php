<?php
/**
 * Multisite network lifecycle.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core;

use Vakanssi\Database\Schema;
use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps per-site Vakanssi data from outliving the site it belongs to.
 *
 * Vakanssi stores candidate records in per-site custom tables
 * (`wp_<id>_vakanssi_*`) and CVs in a per-site protected directory. WordPress
 * only knows how to drop the tables IT created, so deleting a site left every
 * Vakanssi table — names, emails, cover letters, CV files — behind in the
 * database indefinitely. A network owner who deletes a site reasonably believes
 * its candidate data is gone; under GDPR that gap matters.
 *
 * Registered on every multisite request where the plugin is loaded. When the
 * plugin is only active on some sites, deletion cleanup depends on the plugin
 * being loaded in the context performing the delete — network activation makes
 * that unconditional.
 */
final class Multisite {

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! is_multisite() ) {
			return;
		}

		add_filter( 'wpmu_drop_tables', array( $this, 'drop_tables' ), 10, 2 );
		add_action( 'wp_delete_site', array( $this, 'delete_site_files' ) );
	}

	/**
	 * Add this plugin's per-site tables to the set WordPress drops when a site
	 * is deleted.
	 *
	 * @param string[] $tables  Table names WordPress will drop.
	 * @param int      $blog_id Id of the site being deleted.
	 * @return string[]
	 */
	public function drop_tables( $tables, $blog_id ) {
		global $wpdb;

		$tables  = (array) $tables;
		$blog_id = (int) $blog_id;

		if ( $blog_id <= 0 ) {
			return $tables;
		}

		// Build the prefix for the site being deleted rather than the current one:
		// this filter fires from the network admin, whose $wpdb->prefix is the
		// deleting site's, not the target's.
		$prefix = $wpdb->get_blog_prefix( $blog_id );

		// Every table the plugin has ever shipped, not just what this build
		// creates: a network that once ran a copy with more tables keeps each site's
		// extra tables (evaluations, candidate tags, ...), which hold candidate
		// data. Core drops each listed table with DROP TABLE IF EXISTS, so a
		// table this site never had costs nothing.
		foreach ( Schema::known_table_names() as $name ) {
			$tables[] = $prefix . 'vakanssi_' . $name;
		}

		return $tables;
	}

	/**
	 * Delete the stored CVs belonging to a site being deleted.
	 *
	 * Runs on `wp_delete_site` (before the site's tables are dropped) and is
	 * scoped by switching into the site, so ProtectedStorage resolves that
	 * site's own directory. Only fires for a real deletion — `wp_delete_site`
	 * does not run when a site is merely archived or marked deleted.
	 *
	 * @param \WP_Site $site The site being deleted.
	 * @return void
	 */
	public function delete_site_files( $site ) {
		if ( ! $site instanceof \WP_Site ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		( new ProtectedStorage() )->delete_storage();
		restore_current_blog();
	}
}
