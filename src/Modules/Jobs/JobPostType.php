<?php
/**
 * Job custom post type.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the public `vakanssi_job` post type.
 *
 * Jobs stay a CPT (not a custom table): volume is low and they benefit from the
 * native editor, revisions, authorship, permalinks, REST, and SEO. All
 * edit/publish/delete capabilities map to the single {@see Capabilities::MANAGE_JOBS}
 * capability; reading is public.
 */
class JobPostType {

	/**
	 * Post type key.
	 */
	const POST_TYPE = 'vakanssi_job';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_post_type' ) );
		// Priority 20: after the work screens (10) so the All-Jobs entry core
		// appends for the CPT already exists and Add New can slot next to it,
		// and before the config screens (90).
		add_action( 'admin_menu', array( $this, 'register_add_new_submenu' ), 20 );
		// Force job titles to plain text on every write path (editor, REST, and
		// programmatic inserts) so a title can never carry markup/script to the
		// front end — the single-job page renders the title via the theme/core
		// block, which we do not control. Belt-and-braces with output escaping.
		add_filter( 'wp_insert_post_data', array( $this, 'enforce_plain_title' ) );
	}

	/**
	 * Register Add New Job as a Hiring submenu carrying MANAGE_JOBS.
	 *
	 * Core never registers the Add New screen for a CPT nested under a string
	 * `show_in_menu` parent — `_add_post_type_submenus()` adds only the
	 * All-Jobs list entry. Without a menu registration for the slug,
	 * `get_admin_page_parent()` resolves no parent for
	 * `post-new.php?post_type=vakanssi_job`, and core's admin-menu access
	 * check falls back to scanning every no-privilege bucket, where it finds
	 * core Posts' `post-new.php` gated on `edit_posts` — a cap hiring roles
	 * deliberately lack. Result: recruiters and HR who hold MANAGE_JOBS (and
	 * can create jobs over REST) got a 403 from the Add New link the jobs
	 * list itself renders. This registration puts the slug in
	 * `$submenu['vakanssi']` with the plugin capability, which the parent
	 * resolver matches via its `"$pagenow?post_type=$typenow"` branch; the
	 * screen itself still enforces the CPT's `create_posts` meta cap.
	 *
	 * @return void
	 */
	public function register_add_new_submenu() {
		global $submenu;

		$type = get_post_type_object( self::POST_TYPE );
		if ( ! $type ) {
			return;
		}

		// Slot directly after the All-Jobs list entry when core has added it
		// (it is absent in contexts that fire admin_menu without the default
		// menus, e.g. tests) — otherwise append.
		$position = null;
		$list     = 'edit.php?post_type=' . self::POST_TYPE;
		foreach ( (array) ( $submenu[ $type->show_in_menu ] ?? array() ) as $index => $item ) {
			if ( $list === $item[2] ) {
				$position = $index + 1;
				break;
			}
		}

		add_submenu_page(
			$type->show_in_menu,
			$type->labels->add_new_item,
			$type->labels->add_new_item,
			Capabilities::MANAGE_JOBS,
			'post-new.php?post_type=' . self::POST_TYPE,
			'',
			$position
		);
	}

	/**
	 * Strip any markup from the job title before it is stored.
	 *
	 * @param array<string, mixed> $data Sanitised, slashed post data to be inserted.
	 * @return array<string, mixed>
	 */
	public function enforce_plain_title( $data ) {
		if ( isset( $data['post_type'], $data['post_title'] ) && self::POST_TYPE === $data['post_type'] ) {
			$data['post_title'] = wp_slash( wp_strip_all_tags( wp_unslash( $data['post_title'] ) ) );
		}

		return $data;
	}

	/**
	 * Register the post type.
	 *
	 * @return void
	 */
	public function register_post_type() {
		$labels = array(
			'name'               => _x( 'Jobs', 'post type general name', 'vakanssi' ),
			'singular_name'      => _x( 'Job', 'post type singular name', 'vakanssi' ),
			'menu_name'          => _x( 'Jobs', 'admin menu', 'vakanssi' ),
			'add_new'            => __( 'Add New', 'vakanssi' ),
			'add_new_item'       => __( 'Add New Job', 'vakanssi' ),
			'edit_item'          => __( 'Edit Job', 'vakanssi' ),
			'new_item'           => __( 'New Job', 'vakanssi' ),
			'view_item'          => __( 'View Job', 'vakanssi' ),
			'search_items'       => __( 'Search Jobs', 'vakanssi' ),
			'not_found'          => __( 'No jobs found', 'vakanssi' ),
			'not_found_in_trash' => __( 'No jobs found in Trash', 'vakanssi' ),
			'all_items'          => __( 'All Jobs', 'vakanssi' ),
		);

		$cap = Capabilities::MANAGE_JOBS;

		// The URL base is configurable (Settings → Job URLs) because two plugins
		// cannot share one rewrite base — see PermalinkBase for collision handling.
		$base = PermalinkBase::base();

		/**
		 * Filter the features the job post type supports.
		 *
		 * Runs before {@see 'vakanssi/jobs/post_type_args'}, which stays the
		 * last word on the full registration args.
		 *
		 * 'thumbnail' is deliberately NOT in the default set. A job posting is
		 * a document, not an article: a decorative photo above the role pushes
		 * the details table and the apply CTA down the page and earns nothing,
		 * and neither the listing nor the JobPosting schema ever read it. With
		 * support off the editor does not offer the panel, so nobody sets an
		 * image that both page templates would then decline to render. Sites
		 * that genuinely want one (an office or team photo) can add it back:
		 *
		 *     add_filter( 'vakanssi/jobs/supports', function ( $supports ) {
		 *         $supports[] = 'thumbnail';
		 *         return $supports;
		 *     } );
		 *
		 * That restores the panel; rendering it is then the theme's business,
		 * through the Site Editor on a block theme or a child-theme copy of
		 * templates/single-jobs.php on a classic one.
		 *
		 * 'custom-fields' exposes the registered job meta through the core REST
		 * endpoint (and the block editor), each guarded by its own auth/sanitize.
		 *
		 * @param string[] $supports Features passed to register_post_type().
		 */
		$supports = apply_filters(
			'vakanssi/jobs/supports',
			array( 'title', 'editor', 'excerpt', 'revisions', 'author', 'custom-fields' )
		);

		// Site owners with their own careers page (e.g. the wizard's
		// [vakanssi_jobs] page) can turn the archive off; single jobs keep the
		// base as their rewrite slug either way. Toggling changes the rewrite
		// rules, so Admin::sanitize_settings() flags the one-shot flush.
		$disable_archive = ! empty( vakanssi_setting( 'disable_archive', false ) );

		$args = array(
			'labels'          => $labels,
			'public'          => true,
			'has_archive'     => $disable_archive ? false : $base,
			'rewrite'         => array(
				'slug'       => $base,
				'with_front' => false,
			),
			// Nest the Jobs CPT inside the Hiring menu (Admin::MENU_SLUG) rather than
			// creating a separate top-level menu. A string parent requires that menu
			// to already exist when core builds the admin menu; the Hiring menu is
			// registered by Admin::register_menu at admin_menu priority 10, so it does.
			// menu_icon / menu_position are top-level-only and therefore removed.
			'show_in_menu'    => 'vakanssi',
			'show_in_rest'    => true,
			'rest_base'       => 'vakanssi-jobs',
			'supports'        => $supports,
			'map_meta_cap'    => true,
			'capability_type' => array( 'vakanssi_job', 'vakanssi_jobs' ),
			'capabilities'    => array(
				// Meta capabilities — DISTINCT names, resolved per-object through
				// map_meta_cap and never granted to roles directly. Critically,
				// these must NOT reuse `vakanssi_manage_jobs` or `read`: doing so
				// registers those names as meta caps, which then break every bare
				// current_user_can( 'vakanssi_manage_jobs' ) / current_user_can( 'read' ).
				'edit_post'              => 'edit_vakanssi_job',
				'read_post'              => 'read_vakanssi_job',
				'delete_post'            => 'delete_vakanssi_job',
				// Primitive/collection capabilities — granted to roles via the
				// single umbrella capability vakanssi_manage_jobs.
				'edit_posts'             => $cap,
				'edit_others_posts'      => $cap,
				'publish_posts'          => $cap,
				'read_private_posts'     => $cap,
				'create_posts'           => $cap,
				'delete_posts'           => $cap,
				'delete_private_posts'   => $cap,
				'delete_published_posts' => $cap,
				'delete_others_posts'    => $cap,
				'edit_private_posts'     => $cap,
				'edit_published_posts'   => $cap,
			),
		);

		/**
		 * Filter the job post-type registration arguments.
		 *
		 * @param array $args Arguments passed to register_post_type().
		 */
		$args = apply_filters( 'vakanssi/jobs/post_type_args', $args );

		register_post_type( self::POST_TYPE, $args );

		// Page mode: with the archive off a Page may own the base slug (the
		// wizard adopts it, so `/careers/` lists and `/careers/{slug}/` are the
		// jobs). The CPT's own rules sit ABOVE the page rules, so the page's
		// second listing page, `/careers/page/2/`, would match the single-job
		// pattern first — as the job named "page", a 404 — and every link the
		// paginated [vakanssi_jobs] prints there would be dead. Route the
		// pattern to the Page explicitly. Only while the archive is off: with
		// it on, has_archive registers the very same pattern for the archive,
		// and the Page is shadowed by it anyway. Toggling the archive or the
		// base already flags the rewrite flush (Admin::sanitize_settings()).
		// Read the RESOLVED has_archive (after the args filter), not the raw
		// setting: a filter that turns the archive back on must not leave a
		// top rule that would send the archive's own /page/2/ to a Page.
		$archive_off = empty( $args['has_archive'] );
		if ( $archive_off && isset( $GLOBALS['wp_rewrite'] ) && $GLOBALS['wp_rewrite'] instanceof \WP_Rewrite ) {
			add_rewrite_rule(
				$base . '/' . $GLOBALS['wp_rewrite']->pagination_base . '/?([0-9]{1,})/?$',
				'index.php?pagename=' . $base . '&paged=$matches[1]',
				'top'
			);
		}
	}
}
