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
		// Job wording for the notices after a save (classic editor) and after
		// a bulk action on All Jobs; core otherwise says "Post updated.".
		add_filter( 'post_updated_messages', array( $this, 'updated_messages' ) );
		add_filter( 'bulk_post_updated_messages', array( $this, 'bulk_updated_messages' ), 10, 2 );
	}

	/**
	 * The notices shown after saving a job in the classic editor.
	 *
	 * Mirrors core's own post messages (wp-admin/edit-form-advanced.php) with
	 * "Job". The block editor reads the item_* labels instead
	 * ({@see self::register_post_type()}). Message 5 (a revision restored)
	 * appears only when core has one for posts, which it builds from the
	 * request; the revision's date is left out rather than read again here.
	 *
	 * @param array<string, array<int, string|false>> $messages Messages per post type.
	 * @return array<string, array<int, string|false>>
	 */
	public function updated_messages( $messages ) {
		if ( ! is_array( $messages ) ) {
			return $messages;
		}
		$post = get_post();
		if ( ! $post instanceof \WP_Post || self::POST_TYPE !== $post->post_type ) {
			return $messages;
		}

		$view      = '';
		$preview   = '';
		$scheduled = '';
		if ( is_post_type_viewable( self::POST_TYPE ) ) {
			$permalink = (string) get_permalink( $post );
			$view      = sprintf( ' <a href="%1$s">%2$s</a>', esc_url( $permalink ), esc_html__( 'View job', 'vakanssi' ) );
			$preview   = sprintf( ' <a target="_blank" href="%1$s">%2$s</a>', esc_url( (string) get_preview_post_link( $post ) ), esc_html__( 'Preview job', 'vakanssi' ) );
			$scheduled = sprintf( ' <a target="_blank" href="%1$s">%2$s</a>', esc_url( $permalink ), esc_html__( 'Preview job', 'vakanssi' ) );
		}
		$when = sprintf(
			/* translators: 1: date, 2: time. */
			__( '%1$s at %2$s', 'vakanssi' ),
			get_the_date( '', $post ),
			get_the_time( '', $post )
		);

		$restored = isset( $messages['post'][5] ) && false !== $messages['post'][5];

		$messages[ self::POST_TYPE ] = array(
			0  => '',
			1  => esc_html__( 'Job updated.', 'vakanssi' ) . $view,
			2  => esc_html__( 'Custom field updated.', 'vakanssi' ),
			3  => esc_html__( 'Custom field deleted.', 'vakanssi' ),
			4  => esc_html__( 'Job updated.', 'vakanssi' ),
			5  => $restored ? esc_html__( 'Job restored from a revision.', 'vakanssi' ) : false,
			6  => esc_html__( 'Job published.', 'vakanssi' ) . $view,
			7  => esc_html__( 'Job saved.', 'vakanssi' ),
			8  => esc_html__( 'Job submitted.', 'vakanssi' ) . $preview,
			/* translators: %s: date and time the job is scheduled to publish. */
			9  => sprintf( esc_html__( 'Job scheduled for: %s.', 'vakanssi' ), '<strong>' . esc_html( $when ) . '</strong>' ) . $scheduled,
			10 => esc_html__( 'Job draft updated.', 'vakanssi' ) . $preview,
		);

		return $messages;
	}

	/**
	 * The notices shown on All Jobs after a bulk action.
	 *
	 * Core prints these (after one sprintf() of the count), so they are
	 * escaped here, as the save messages above are.
	 *
	 * @param array<string, array<string, string>> $messages Messages per post type.
	 * @param array<string, int>                   $counts   Items affected per action.
	 * @return array<string, array<string, string>>
	 */
	public function bulk_updated_messages( $messages, $counts ) {
		if ( ! is_array( $messages ) ) {
			return $messages;
		}
		$counts = wp_parse_args(
			is_array( $counts ) ? $counts : array(),
			array(
				'updated'   => 0,
				'locked'    => 0,
				'deleted'   => 0,
				'trashed'   => 0,
				'untrashed' => 0,
			)
		);

		$messages[ self::POST_TYPE ] = array(
			/* translators: %s: number of jobs. */
			'updated'   => esc_html( _n( '%s job updated.', '%s jobs updated.', (int) $counts['updated'], 'vakanssi' ) ),
			/* translators: %s: number of jobs. */
			'locked'    => esc_html( _n( '%s job not updated, somebody is editing it.', '%s jobs not updated, somebody is editing them.', (int) $counts['locked'], 'vakanssi' ) ),
			/* translators: %s: number of jobs. */
			'deleted'   => esc_html( _n( '%s job permanently deleted.', '%s jobs permanently deleted.', (int) $counts['deleted'], 'vakanssi' ) ),
			/* translators: %s: number of jobs. */
			'trashed'   => esc_html( _n( '%s job moved to the Trash.', '%s jobs moved to the Trash.', (int) $counts['trashed'], 'vakanssi' ) ),
			/* translators: %s: number of jobs. */
			'untrashed' => esc_html( _n( '%s job restored from the Trash.', '%s jobs restored from the Trash.', (int) $counts['untrashed'], 'vakanssi' ) ),
		);

		return $messages;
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
			'name'                     => _x( 'Jobs', 'post type general name', 'vakanssi' ),
			'singular_name'            => _x( 'Job', 'post type singular name', 'vakanssi' ),
			'menu_name'                => _x( 'Jobs', 'admin menu', 'vakanssi' ),
			'add_new'                  => __( 'Add New', 'vakanssi' ),
			'add_new_item'             => __( 'Add New Job', 'vakanssi' ),
			'edit_item'                => __( 'Edit Job', 'vakanssi' ),
			'new_item'                 => __( 'New Job', 'vakanssi' ),
			'view_item'                => __( 'View Job', 'vakanssi' ),
			'search_items'             => __( 'Search Jobs', 'vakanssi' ),
			'not_found'                => __( 'No jobs found', 'vakanssi' ),
			'not_found_in_trash'       => __( 'No jobs found in Trash', 'vakanssi' ),
			'all_items'                => __( 'All Jobs', 'vakanssi' ),
			'view_items'               => __( 'View Jobs', 'vakanssi' ),
			'archives'                 => __( 'Job Archives', 'vakanssi' ),
			'attributes'               => __( 'Job Attributes', 'vakanssi' ),
			'insert_into_item'         => __( 'Insert into job', 'vakanssi' ),
			'uploaded_to_this_item'    => __( 'Uploaded to this job', 'vakanssi' ),
			'filter_items_list'        => __( 'Filter jobs list', 'vakanssi' ),
			'items_list_navigation'    => __( 'Jobs list navigation', 'vakanssi' ),
			'items_list'               => __( 'Jobs list', 'vakanssi' ),
			// The block editor's notices after a save.
			'item_published'           => __( 'Job published.', 'vakanssi' ),
			'item_published_privately' => __( 'Job published privately.', 'vakanssi' ),
			'item_reverted_to_draft'   => __( 'Job reverted to draft.', 'vakanssi' ),
			'item_trashed'             => __( 'Job trashed.', 'vakanssi' ),
			'item_scheduled'           => __( 'Job scheduled.', 'vakanssi' ),
			'item_updated'             => __( 'Job updated.', 'vakanssi' ),
			'item_link'                => __( 'Job Link', 'vakanssi' ),
			'item_link_description'    => __( 'A link to a job.', 'vakanssi' ),
		);

		$cap = Capabilities::MANAGE_JOBS;

		// The URL base is configurable (Settings → Jobs & Careers → Job URLs) because two plugins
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
