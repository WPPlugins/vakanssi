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
		// Department reads over REST (see visible_departments()).
		add_filter( 'rest_' . self::DEPARTMENT . '_query', array( $this, 'limit_department_list' ), PHP_INT_MAX, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'hide_department_read' ), 10, 3 );
		add_filter( 'rest_prepare_' . self::DEPARTMENT, array( $this, 'public_department_count' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_prepare_' . JobPostType::POST_TYPE, array( $this, 'withhold_protected_job_departments' ), 10, 3 );
		add_filter( 'rest_' . JobPostType::POST_TYPE . '_query', array( $this, 'keep_protected_jobs_out_of_team_filters' ), 10, 2 );
	}

	/**
	 * The visible departments, worked out once per REST request: the list
	 * filter and each listed term's count read the same answer.
	 *
	 * @var array{request: mixed, counts: array<int, int>}|null
	 */
	private $visible_for = null;

	/**
	 * {@see self::visible_departments()} for one REST request, computed once.
	 *
	 * @param mixed $request The REST request being served.
	 * @return array<int, int>
	 */
	private function visible_for_request( $request ) {
		if ( null === $this->visible_for || ! $request instanceof \WP_REST_Request || $this->visible_for['request'] !== $request ) {
			$this->visible_for = array(
				'request' => $request,
				'counts'  => self::visible_departments(),
			);
		}
		return $this->visible_for['counts'];
	}

	/**
	 * Whether the current user reads every department over REST.
	 *
	 * @return bool
	 */
	private static function reads_all_departments() {
		return current_user_can( Capabilities::MANAGE_JOBS );
	}

	/**
	 * The departments a REST reader who cannot manage jobs may see: term id
	 * => how many publicly listed jobs it is directly assigned to. Parent
	 * teams of those are included (0 when no job sits in the parent itself),
	 * as the careers team picker offers them.
	 *
	 * Core lets anyone read every term of a taxonomy that is in the REST API.
	 * For departments that listed every team, with its description and job
	 * count, including teams used only by draft, private, pending,
	 * password-protected, expired or sample jobs, which the careers page never
	 * shows. Publicly listed means what the careers listing's own query asks
	 * for (Shortcodes::query_jobs(), CareersArchive::archive_query()):
	 * published, no password, not past its closing date. The published status
	 * alone leaves out drafts, pending, private and sample jobs.
	 *
	 * Job managers, who use the block editor's Departments panel, read every
	 * team as before. Writes are untouched: core already requires the
	 * taxonomy's MANAGE_JOBS capabilities for them.
	 *
	 * @return array<int, int>
	 */
	private static function visible_departments() {
		$ids = get_posts(
			array(
				'post_type'      => JobPostType::POST_TYPE,
				'post_status'    => 'publish',
				'has_password'   => false,
				'meta_query'     => JobFields::open_jobs_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the careers listing's open-jobs clause, ids only, once per department REST read by someone who cannot manage jobs.
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		if ( ! $ids ) {
			return array();
		}

		$terms = wp_get_object_terms( array_map( 'intval', $ids ), self::DEPARTMENT, array( 'fields' => 'all_with_object_id' ) );
		if ( is_wp_error( $terms ) ) {
			return array();
		}

		$counts = array();
		foreach ( $terms as $term ) {
			$id            = (int) $term->term_id;
			$counts[ $id ] = ( $counts[ $id ] ?? 0 ) + 1;
		}
		foreach ( array_keys( $counts ) as $id ) {
			foreach ( get_ancestors( $id, self::DEPARTMENT, 'taxonomy' ) as $ancestor ) {
				$counts[ (int) $ancestor ] = $counts[ (int) $ancestor ] ?? 0;
			}
		}

		return $counts;
	}

	/**
	 * Narrow `GET wp/v2/vakanssi_department` to the visible departments.
	 *
	 * Core passes the same args to wp_count_terms() for the total headers, so
	 * those count only what is listed. get_terms() ignores `exclude` once
	 * `include` is set, so a requested exclusion is applied here; an empty
	 * result becomes an id no term can have (see the note at the end: term
	 * id 0 matches everything on WordPress 6.6), because an empty `include`
	 * would match everything. A requested `include` keeps its own order, for
	 * `orderby=include`. `orderby=count` would sort by core's stored count,
	 * which includes hidden jobs, so it sorts by the public count instead;
	 * `orderby=description` sorts by name, as the description is withheld.
	 * `?post=` of a password-protected job the reader may not open lists
	 * nothing, as the job endpoint withholds its teams
	 * ({@see self::withhold_protected_job_departments()}); the job's embedded
	 * teams (`_embed`) are fetched through that same `?post=` link. Runs last
	 * so no earlier callback widens it.
	 *
	 * @param array<string, mixed> $args    get_terms() arguments.
	 * @param mixed                $request The request.
	 * @return array<string, mixed>
	 */
	public function limit_department_list( $args, $request = null ) {
		if ( ! is_array( $args ) || self::reads_all_departments() ) {
			return $args;
		}

		$counts = $this->visible_for_request( $request );
		$ids    = array_keys( $counts );
		if ( ! empty( $args['include'] ) ) {
			$ids = array_intersect( wp_parse_id_list( $args['include'] ), $ids );
		}
		if ( ! empty( $args['exclude'] ) ) {
			$ids = array_diff( $ids, wp_parse_id_list( $args['exclude'] ) );
		}
		if ( ! empty( $args['post'] ) ) {
			foreach ( wp_parse_id_list( $args['post'] ) as $post_id ) {
				$post = get_post( $post_id );
				if ( $post instanceof \WP_Post && ! self::reads_protected_job( $post, $request ) ) {
					$ids = array();
				}
			}
		}
		$ids = array_values( $ids );

		// The description is blanked for these readers
		// (public_department_count()), so sorting by it would reveal it.
		if ( isset( $args['orderby'] ) && 'description' === $args['orderby'] ) {
			$args['orderby'] = 'name';
		}

		if ( isset( $args['orderby'] ) && 'count' === $args['orderby'] ) {
			// Ascending public count, then id; get_terms() applies `order`
			// to the FIELD() list, so DESC reverses it.
			usort(
				$ids,
				static function ( $a, $b ) use ( $counts ) {
					return array( $counts[ $a ], $a ) <=> array( $counts[ $b ], $b );
				}
			);
			$args['orderby'] = 'include';
		}

		// Nothing visible must list nothing. Not `array( 0 )`: up to at
		// least WordPress 6.6, WP_Term_Query only adds the IN () clause when
		// the imploded list is non-empty, and the string "0" is empty, so
		// `include => [0]` lists EVERY term. No term can have this id.
		$args['include'] = $ids ? $ids : array( PHP_INT_MAX );
		unset( $args['exclude'], $args['exclude_tree'] );

		return $args;
	}

	/**
	 * Answer `GET wp/v2/vakanssi_department/<id>` for a hidden department the
	 * way core answers for a missing one (404, rest_term_invalid).
	 *
	 * @param mixed                $response Result so far (null to carry on).
	 * @param array<string, mixed> $handler  The matched route handler.
	 * @param mixed                $request  The request.
	 * @return mixed
	 */
	public function hide_department_read( $response, $handler, $request ) {
		unset( $handler );
		if ( null !== $response || ! $request instanceof \WP_REST_Request
			|| ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true )
			// Case-insensitive, as core's own route matching is.
			|| ! preg_match( '#^/wp/v2/' . self::DEPARTMENT . '/(\d+)/?$#i', (string) $request->get_route(), $m )
			|| self::reads_all_departments() ) {
			return $response;
		}

		if ( isset( $this->visible_for_request( $request )[ (int) $m[1] ] ) ) {
			return $response;
		}

		return new \WP_Error( 'rest_term_invalid', __( 'Term does not exist.', 'vakanssi' ), array( 'status' => 404 ) );
	}

	/**
	 * Report a department's publicly listed jobs, not every published one, to
	 * a REST reader who cannot manage jobs, and blank its description, which
	 * is an internal note (the term screen says candidates never see it).
	 *
	 * @param mixed $response Prepared response (WP_REST_Response).
	 * @param mixed $term     The term (WP_Term).
	 * @param mixed $request  The request (WP_REST_Request).
	 * @return mixed
	 */
	public function public_department_count( $response, $term, $request = null ) {
		if ( ! $response instanceof \WP_REST_Response || ! $term instanceof \WP_Term || self::reads_all_departments() ) {
			return $response;
		}

		$data = $response->get_data();
		if ( is_array( $data ) ) {
			if ( array_key_exists( 'count', $data ) ) {
				$data['count'] = (int) ( $this->visible_for_request( $request )[ (int) $term->term_id ] ?? 0 );
			}
			if ( array_key_exists( 'description', $data ) ) {
				$data['description'] = '';
			}
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Blank a password-protected job's department ids for a REST reader who
	 * may not open the job.
	 *
	 * The careers listing leaves a protected job out, and the department
	 * reads above hide a team used only by one, but the job endpoint printed
	 * the job's team ids to anyone. Same entitlement as
	 * {@see JobFields::withhold_protected_job_fields()}, which blanks the
	 * job's fields there: whoever can edit the job, or supplies its password,
	 * reads them.
	 *
	 * @param mixed $response Prepared response (WP_REST_Response).
	 * @param mixed $post     The job (WP_Post).
	 * @param mixed $request  The request (WP_REST_Request).
	 * @return mixed
	 */
	public function withhold_protected_job_departments( $response, $post, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post || self::reads_protected_job( $post, $request ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( is_array( $data ) && array_key_exists( self::DEPARTMENT, $data ) ) {
			$data[ self::DEPARTMENT ] = array();
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Whether this REST reader may see a job's teams: always for a job with
	 * no password; for a password-protected job, only someone who can edit
	 * it or who supplied its password.
	 *
	 * The same test {@see JobFields::withhold_protected_job_fields()} applies
	 * to the job's fields, so a reader gets both or neither. It differs from
	 * core's own password check in three deliberate ways: edit rights count
	 * in every context (core lets an editor past the password only in
	 * context=edit), a password of "0" is a real password (core treats it as
	 * no password), and the front-end password cookie is not honoured (only
	 * the request's own `password` parameter is).
	 *
	 * @param \WP_Post $post    The job.
	 * @param mixed    $request The request (WP_REST_Request).
	 * @return bool
	 */
	private static function reads_protected_job( \WP_Post $post, $request ) {
		$password = (string) $post->post_password;
		if ( '' === $password || current_user_can( 'edit_post', $post->ID ) ) {
			return true;
		}
		// Compared against '' and not with empty(): "0" is a valid password.
		$supplied = $request instanceof \WP_REST_Request ? (string) $request->get_param( 'password' ) : '';
		return '' !== $supplied && hash_equals( $password, $supplied );
	}

	/**
	 * Leave password-protected jobs out of a job collection filtered by team,
	 * for a reader who cannot manage jobs.
	 *
	 * With the ids blanked above, `?vakanssi_department=<id>` (or the
	 * `_exclude` twin) would still say which team a protected job is in. The
	 * unfiltered collection keeps listing it, as core does.
	 *
	 * @param array<string, mixed> $args    WP_Query arguments.
	 * @param mixed                $request The request (WP_REST_Request).
	 * @return array<string, mixed>
	 */
	public function keep_protected_jobs_out_of_team_filters( $args, $request ) {
		if ( ! $request instanceof \WP_REST_Request || current_user_can( Capabilities::MANAGE_JOBS ) ) {
			return $args;
		}
		if ( ! empty( $request->get_param( self::DEPARTMENT ) ) || ! empty( $request->get_param( self::DEPARTMENT . '_exclude' ) ) ) {
			$args['has_password'] = false;
		}
		return $args;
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
					'name'                     => _x( 'Departments', 'taxonomy general name', 'vakanssi' ),
					'singular_name'            => _x( 'Department', 'taxonomy singular name', 'vakanssi' ),
					'menu_name'                => __( 'Departments', 'vakanssi' ),
					'all_items'                => __( 'All Departments', 'vakanssi' ),
					'edit_item'                => __( 'Edit Department', 'vakanssi' ),
					'view_item'                => __( 'View Department', 'vakanssi' ),
					'update_item'              => __( 'Update Department', 'vakanssi' ),
					'add_new_item'             => __( 'Add New Department', 'vakanssi' ),
					'new_item_name'            => __( 'New Department Name', 'vakanssi' ),
					'parent_item'              => __( 'Parent Department', 'vakanssi' ),
					'parent_item_colon'        => __( 'Parent Department:', 'vakanssi' ),
					'search_items'             => __( 'Search Departments', 'vakanssi' ),
					'not_found'                => __( 'No departments found.', 'vakanssi' ),
					'no_terms'                 => __( 'No departments', 'vakanssi' ),
					'back_to_items'            => __( 'Go to Departments', 'vakanssi' ),
					'items_list'               => __( 'Departments list', 'vakanssi' ),
					'items_list_navigation'    => __( 'Departments list navigation', 'vakanssi' ),
					'filter_by_item'           => __( 'Filter by department', 'vakanssi' ),
					'item_link'                => __( 'Department Link', 'vakanssi' ),
					'item_link_description'    => __( 'A link to a department.', 'vakanssi' ),
					// Help under the add/edit form fields, printed by core as
					// is. Core's defaults talk about Jazz, URLs and themes.
					'name_field_description'   => __( 'Candidates see this as the team on the careers page.', 'vakanssi' ),
					'slug_field_description'   => __( 'The department attribute of the [vakanssi_jobs] shortcode takes this, to list this team and its sub-teams.', 'vakanssi' ),
					'parent_field_description' => __( 'Makes this a sub-team. Its jobs also show when the parent team is picked.', 'vakanssi' ),
					'desc_field_description'   => __( 'Optional. Only people who manage jobs see it; candidates never do.', 'vakanssi' ),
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
					'name'                     => _x( 'Locations', 'taxonomy general name', 'vakanssi' ),
					'singular_name'            => _x( 'Location', 'taxonomy singular name', 'vakanssi' ),
					'menu_name'                => __( 'Locations', 'vakanssi' ),
					'add_new_item'             => __( 'Add New Location', 'vakanssi' ),
					'search_items'             => __( 'Search Locations', 'vakanssi' ),
					'all_items'                => __( 'All Locations', 'vakanssi' ),
					'edit_item'                => __( 'Edit Location', 'vakanssi' ),
					'view_item'                => __( 'View Location', 'vakanssi' ),
					'update_item'              => __( 'Update Location', 'vakanssi' ),
					'new_item_name'            => __( 'New Location Name', 'vakanssi' ),
					'parent_item'              => __( 'Parent Location', 'vakanssi' ),
					'parent_item_colon'        => __( 'Parent Location:', 'vakanssi' ),
					'not_found'                => __( 'No locations found.', 'vakanssi' ),
					'no_terms'                 => __( 'No locations', 'vakanssi' ),
					'back_to_items'            => __( 'Go to Locations', 'vakanssi' ),
					'items_list'               => __( 'Locations list', 'vakanssi' ),
					'items_list_navigation'    => __( 'Locations list navigation', 'vakanssi' ),
					'filter_by_item'           => __( 'Filter by location', 'vakanssi' ),
					'item_link'                => __( 'Location Link', 'vakanssi' ),
					'item_link_description'    => __( 'A link to a location.', 'vakanssi' ),
					'name_field_description'   => __( 'The name offered in the Location field when you edit a job.', 'vakanssi' ),
					'slug_field_description'   => __( 'The location attribute of the [vakanssi_jobs] shortcode takes this, to list jobs here and in places inside it.', 'vakanssi' ),
					'parent_field_description' => __( 'Puts this location inside a broader one, such as a city in a country. Listing jobs by the broader one includes this one.', 'vakanssi' ),
					'desc_field_description'   => __( 'Optional. Only people who manage jobs see it; candidates never do.', 'vakanssi' ),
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
				// Off in Quick Edit and Bulk Edit on All Jobs for the same
				// reason: those set the terms and leave the job's city text
				// behind, so the page and Google showed the old place while the
				// listing filter used the new one. With this off, neither panel
				// renders a Locations checklist.
				'show_in_quick_edit' => false,
				'rewrite'            => false,
				'query_var'          => false,
				'capabilities'       => $caps,
			)
		);
	}
}
