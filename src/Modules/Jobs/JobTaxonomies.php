<?php
/**
 * Job taxonomies.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the department and location taxonomies for grouping and filtering
 * the careers listing. Term management maps to {@see Capabilities::MANAGE_JOBS}.
 *
 * (Precise, schema-grade location lives in the structured JobFields address; this
 * taxonomy is the coarse, human label used for browsing/filtering, e.g. "Remote",
 * "Tel Aviv", "London".)
 */
class JobTaxonomies {

	/** Hierarchical department taxonomy. */
	const DEPARTMENT = 'vakanssi_department';

	/** Hierarchical location taxonomy (e.g. Remote, Tel Aviv, London). */
	const LOCATION = 'vakanssi_location';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_taxonomies' ) );
	}

	/**
	 * Register the taxonomies.
	 *
	 * @return void
	 */
	public function register_taxonomies() {
		$caps = array(
			'manage_terms' => Capabilities::MANAGE_JOBS,
			'edit_terms'   => Capabilities::MANAGE_JOBS,
			'delete_terms' => Capabilities::MANAGE_JOBS,
			'assign_terms' => Capabilities::MANAGE_JOBS,
		);

		// Filter-only taxonomies: no public archive (so they cannot be shadowed
		// by the job CPT's `jobs/*` attachment rewrite rules, and we don't ship
		// thin, content-less archive pages). Still fully usable in the admin, the
		// block editor, and the REST API for assigning and filtering jobs. Public
		// browsing happens through the careers surface ([vakanssi_jobs] filters).
		register_taxonomy(
			self::DEPARTMENT,
			JobPostType::POST_TYPE,
			array(
				'labels'             => array(
					'name'          => _x( 'Departments', 'taxonomy general name', 'vakanssi' ),
					'singular_name' => _x( 'Department', 'taxonomy singular name', 'vakanssi' ),
					'menu_name'     => __( 'Departments', 'vakanssi' ),
				),
				'hierarchical'       => true,
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => true,
				'show_in_menu'       => true,
				'show_in_nav_menus'  => false,
				'show_admin_column'  => true,
				'show_in_rest'       => true,
				'rewrite'            => false,
				'query_var'          => false,
				'capabilities'       => $caps,
			)
		);

		register_taxonomy(
			self::LOCATION,
			JobPostType::POST_TYPE,
			array(
				'labels'             => array(
					'name'          => _x( 'Locations', 'taxonomy general name', 'vakanssi' ),
					'singular_name' => _x( 'Location', 'taxonomy singular name', 'vakanssi' ),
					'menu_name'     => __( 'Locations', 'vakanssi' ),
					'add_new_item'  => __( 'Add New Location', 'vakanssi' ),
					'search_items'  => __( 'Search Locations', 'vakanssi' ),
					'all_items'     => __( 'All Locations', 'vakanssi' ),
				),
				'hierarchical'       => true,
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => true,
				'show_in_menu'       => true,
				'show_in_nav_menus'  => false,
				'show_admin_column'  => true,
				// The Job details meta box (LocationTermSync + JobFields'
				// Location picker) now owns term assignment via a
				// server-rendered <select>, so the block-editor sidebar
				// taxonomy panel is turned off (meta_box_cb => false) and the
				// taxonomy is pulled from the REST index (nothing consumes it
				// over REST). The Locations admin screen and the admin-column
				// listing (show_ui / show_admin_column) are left on.
				'show_in_rest'       => false,
				'meta_box_cb'        => false,
				'rewrite'            => false,
				'query_var'          => false,
				'capabilities'       => $caps,
			)
		);
	}
}
