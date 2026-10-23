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
		// Priority 21: right after JobPostType adds Add New Job (20), so the
		// term screens slot in after it, the way core lists Categories and
		// Tags under Posts.
		add_action( 'admin_menu', array( $this, 'register_submenus' ), 21 );
		add_action( 'admin_head', array( $this, 'highlight_hiring_menu' ) );
	}

	/**
	 * Submenu slug of a taxonomy's term screen, exactly as core's edit-tags.php
	 * and term.php set `$submenu_file` (with `&amp;`), so core marks the entry
	 * current on both screens.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string
	 */
	private static function submenu_slug( $taxonomy ) {
		return 'edit-tags.php?taxonomy=' . $taxonomy . '&amp;post_type=' . JobPostType::POST_TYPE;
	}

	/**
	 * Add Departments and Locations to the Hiring menu.
	 *
	 * Core adds a taxonomy's menu entry only under a post type that has its own
	 * top-level menu. Jobs nest under Hiring (`show_in_menu` => 'vakanssi'), so
	 * both term screens were reachable only by URL. Each entry carries the
	 * taxonomy's own `manage_terms` capability (MANAGE_JOBS), so a role that
	 * cannot manage terms is never shown it.
	 *
	 * @return void
	 */
	public function register_submenus() {
		global $submenu;

		$type = get_post_type_object( JobPostType::POST_TYPE );
		if ( ! $type || ! is_string( $type->show_in_menu ) || '' === $type->show_in_menu ) {
			return;
		}
		$parent = $type->show_in_menu;

		// After Add New Job when it is there, else after All Jobs, else appended.
		$position = null;
		$anchors  = array( 'post-new.php?post_type=' . JobPostType::POST_TYPE, 'edit.php?post_type=' . JobPostType::POST_TYPE );
		foreach ( $anchors as $anchor ) {
			foreach ( (array) ( $submenu[ $parent ] ?? array() ) as $index => $item ) {
				if ( isset( $item[2] ) && $anchor === $item[2] ) {
					$position = $index + 1;
					break 2;
				}
			}
		}

		foreach ( array( self::DEPARTMENT, self::LOCATION ) as $taxonomy ) {
			$tax = get_taxonomy( $taxonomy );
			if ( ! $tax || ! $tax->show_ui ) {
				continue;
			}
			add_submenu_page(
				$parent,
				$tax->labels->name,
				$tax->labels->menu_name,
				$tax->cap->manage_terms,
				self::submenu_slug( $taxonomy ),
				'',
				$position
			);
			if ( null !== $position ) {
				++$position;
			}
		}
	}

	/**
	 * Open the Hiring menu on the Departments and Locations screens.
	 *
	 * Core sets `$parent_file` to `edit.php?post_type=vakanssi_job` there, which
	 * is not a top-level menu, so no menu opened and nothing was highlighted.
	 * Runs on admin_head: after edit-tags.php and term.php set `$parent_file`,
	 * and before wp-admin/menu-header.php reads it to mark the open menu.
	 *
	 * @return void
	 */
	public function highlight_hiring_menu() {
		global $parent_file;

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->base, array( 'edit-tags', 'term' ), true )
			|| ! in_array( $screen->taxonomy, array( self::DEPARTMENT, self::LOCATION ), true ) ) {
			return;
		}

		$type = get_post_type_object( JobPostType::POST_TYPE );
		if ( $type && is_string( $type->show_in_menu ) && '' !== $type->show_in_menu ) {
			$parent_file = $type->show_in_menu; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the open-menu slug core reads in menu-header.php; set only on this plugin's own two term screens.
		}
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
					'name'                  => _x( 'Departments', 'taxonomy general name', 'vakanssi' ),
					'singular_name'         => _x( 'Department', 'taxonomy singular name', 'vakanssi' ),
					'menu_name'             => __( 'Departments', 'vakanssi' ),
					'all_items'             => __( 'All Departments', 'vakanssi' ),
					'edit_item'             => __( 'Edit Department', 'vakanssi' ),
					'view_item'             => __( 'View Department', 'vakanssi' ),
					'update_item'           => __( 'Update Department', 'vakanssi' ),
					'add_new_item'          => __( 'Add New Department', 'vakanssi' ),
					'new_item_name'         => __( 'New Department Name', 'vakanssi' ),
					'parent_item'           => __( 'Parent Department', 'vakanssi' ),
					'parent_item_colon'     => __( 'Parent Department:', 'vakanssi' ),
					'search_items'          => __( 'Search Departments', 'vakanssi' ),
					'not_found'             => __( 'No departments found.', 'vakanssi' ),
					'no_terms'              => __( 'No departments', 'vakanssi' ),
					'back_to_items'         => __( 'Go to Departments', 'vakanssi' ),
					'items_list'            => __( 'Departments list', 'vakanssi' ),
					'items_list_navigation' => __( 'Departments list navigation', 'vakanssi' ),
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
					'name'                  => _x( 'Locations', 'taxonomy general name', 'vakanssi' ),
					'singular_name'         => _x( 'Location', 'taxonomy singular name', 'vakanssi' ),
					'menu_name'             => __( 'Locations', 'vakanssi' ),
					'add_new_item'          => __( 'Add New Location', 'vakanssi' ),
					'search_items'          => __( 'Search Locations', 'vakanssi' ),
					'all_items'             => __( 'All Locations', 'vakanssi' ),
					'edit_item'             => __( 'Edit Location', 'vakanssi' ),
					'view_item'             => __( 'View Location', 'vakanssi' ),
					'update_item'           => __( 'Update Location', 'vakanssi' ),
					'new_item_name'         => __( 'New Location Name', 'vakanssi' ),
					'parent_item'           => __( 'Parent Location', 'vakanssi' ),
					'parent_item_colon'     => __( 'Parent Location:', 'vakanssi' ),
					'not_found'             => __( 'No locations found.', 'vakanssi' ),
					'no_terms'              => __( 'No locations', 'vakanssi' ),
					'back_to_items'         => __( 'Go to Locations', 'vakanssi' ),
					'items_list'            => __( 'Locations list', 'vakanssi' ),
					'items_list_navigation' => __( 'Locations list navigation', 'vakanssi' ),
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
