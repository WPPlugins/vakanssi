<?php
/**
 * Sample jobs: kept off the public site, previewable by staff.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The visibility contract for the example jobs the setup wizard installs
 * ({@see \Vakanssi\Admin\SampleContent}).
 *
 * Sample jobs used to be ordinary published posts with a `_vakanssi_demo` meta
 * flag that nothing on the front end read. So a site that clicked "Add sample
 * data" advertised three invented roles to every visitor, in Google for Jobs
 * markup, and took real applications for them.
 *
 * WHY A POST STATUS AND NOT A META FILTER
 * ---------------------------------------
 * Hiding by the flag would mean finding and filtering every query that lists
 * or shows a job: the careers shortcode, block and archive, the single page,
 * "Other open roles", search, feeds, core's sitemap, Yoast / Rank Math /
 * AIOSEO sitemaps, the REST collection, Elementor and Divi loops, related-posts
 * plugins. Miss one, today or in a future release, and it leaks. A status that
 * is not public is the opposite default: WordPress core and every plugin that
 * asks for published posts already leave it out, the single page is a 404
 * for visitors, the intake refuses it (it accepts `publish` only), and the
 * JobPosting schema needs a published job. Showing a sample is the exception
 * the plugin opts into, in the two listing queries it owns, for staff only.
 *
 * The status is `protected` (like a draft): the single page opens for a user
 * who may edit the job, as a preview. It is deliberately NOT `private`: core
 * lists private posts to their author even when that author can no longer
 * read private posts. Core's `read_post` also lets a post's author read it in
 * any non-public status, so {@see map_read_cap()} narrows that to staff: a
 * sample job must never reach a non-staff account, even its demoted author.
 * `exclude_from_search` keeps it out of `post_status => 'any'` queries, which
 * a third-party front-end loop may run for a visitor.
 *
 * The `_vakanssi_demo` flag stays as the removal bookkeeping
 * ({@see \Vakanssi\Admin\SampleContent::remove()}). A job that is published on
 * purpose (the editor's Publish button) stops being a sample: the flag goes,
 * so the flag can never sit on a public job and removal never deletes a role
 * the owner chose to run.
 */
final class SampleJobs {

	/**
	 * The post status sample jobs live in.
	 */
	const STATUS = 'vakanssi_sample';

	/**
	 * Post meta flagging a job as sample content (removal bookkeeping).
	 * {@see \Vakanssi\Admin\SampleContent::JOB_FLAG} is this same key.
	 */
	const FLAG = '_vakanssi_demo';

	/**
	 * Option (vakanssi_ prefixed via helpers) listing the ids of jobs the
	 * upgrade moved out of public view, so the Status tab can name them.
	 */
	const HIDDEN_OPTION = 'sample_hidden_on_upgrade';

	/**
	 * The job set_status() is writing, while it writes; 0 otherwise.
	 *
	 * @var int
	 */
	private static $status_only = 0;

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		// Priority 5: before anything on `init` 10 can query jobs.
		add_action( 'init', array( $this, 'register_status' ), 5 );
		add_action( 'transition_post_status', array( $this, 'adopt_on_publish' ), 10, 3 );
		add_action( 'vakanssi/upgraded', array( $this, 'hide_legacy_sample_jobs' ) );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'map_meta_cap', array( $this, 'map_read_cap' ), 10, 4 );
		// Late, after every sanitiser: the stored values are what goes back.
		add_filter( 'wp_insert_post_data', array( $this, 'keep_stored_fields' ), 999, 2 );
		add_filter( 'wp_insert_post_empty_content', array( $this, 'allow_empty_for_status_change' ), 999, 2 );
	}

	/**
	 * Register the sample status.
	 *
	 * @return void
	 */
	public function register_status() {
		if ( get_post_status_object( self::STATUS ) ) {
			return;
		}

		register_post_status(
			self::STATUS,
			array(
				'label'                     => _x( 'Sample', 'job status', 'vakanssi' ),
				'public'                    => false,
				'publicly_queryable'        => false,
				'protected'                 => true,
				'private'                   => false,
				'internal'                  => false,
				'exclude_from_search'       => true,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: number of sample jobs. */
				'label_count'               => _n_noop( 'Sample <span class="count">(%s)</span>', 'Sample <span class="count">(%s)</span>', 'vakanssi' ),
			)
		);
	}

	/**
	 * Whether a job is sample content: in the sample status, or still carrying
	 * the flag (a job seeded before the status existed, until the upgrade
	 * routine has moved it).
	 *
	 * @param int|\WP_Post $post Job.
	 * @return bool
	 */
	public static function is_sample( $post ) {
		$post = get_post( $post );
		if ( ! $post instanceof \WP_Post || JobPostType::POST_TYPE !== $post->post_type ) {
			return false;
		}

		return self::STATUS === $post->post_status || '1' === (string) get_post_meta( $post->ID, self::FLAG, true );
	}

	/**
	 * Whether the current user may see sample jobs on the front end: whoever
	 * may edit jobs. The same capability core checks before it opens the
	 * single page of a job in a protected status.
	 *
	 * @return bool
	 */
	public static function viewer_is_staff() {
		return is_user_logged_in() && current_user_can( Capabilities::MANAGE_JOBS );
	}

	/**
	 * The post statuses a careers listing shows the current viewer: published
	 * jobs, plus sample jobs for staff, so the owner can see what the careers
	 * page will look like.
	 *
	 * @return string[]
	 */
	public static function listing_statuses() {
		return self::viewer_is_staff() ? array( 'publish', self::STATUS ) : array( 'publish' );
	}

	/**
	 * The notice a staff member sees above a listing that includes sample jobs,
	 * or at the top of a sample job's own page.
	 *
	 * @param string $context 'listing' or 'job'.
	 * @return string Escaped markup.
	 */
	public static function staff_notice( $context ) {
		$text = 'job' === $context
			? __( 'Sample job. Only signed-in staff can see this page: visitors never see sample jobs, search engines do not index them, and they do not take applications.', 'vakanssi' )
			: __( 'You are signed in, so this list includes the sample jobs. Visitors never see them, and sample jobs do not take applications.', 'vakanssi' );

		return '<p class="vakanssi-notice" role="note" data-vakanssi-sample-notice="1">' . esc_html( $text ) . '</p>';
	}

	/**
	 * A sample job that is published on purpose becomes a real job: drop the
	 * flag, so a public job never carries it and removing sample content never
	 * deletes a role the owner chose to publish.
	 *
	 * Only a real transition INTO publish counts. A job that was already
	 * published (one seeded before this status existed) and is merely saved
	 * again keeps its flag, so the upgrade routine still finds it.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public function adopt_on_publish( $new_status, $old_status, $post ) {
		if ( $new_status === $old_status || ! in_array( $new_status, array( 'publish', 'future' ), true ) ) {
			return;
		}
		if ( ! $post instanceof \WP_Post || JobPostType::POST_TYPE !== $post->post_type ) {
			return;
		}
		if ( '1' !== (string) get_post_meta( $post->ID, self::FLAG, true ) ) {
			return;
		}

		delete_post_meta( $post->ID, self::FLAG );
	}

	/**
	 * Upgrade: move sample jobs seeded by an older version (published, or
	 * scheduled, with the flag) into the sample status. Nothing is deleted.
	 *
	 * Through wp_update_post() rather than a bare SQL write, so the hooks a
	 * page cache listens to fire and a cached careers page or job page that
	 * still shows the role is purged. Idempotent: a second run finds nothing.
	 *
	 * @return int How many jobs were moved.
	 */
	public function hide_legacy_sample_jobs() {
		// `vakanssi/upgraded` fires from maybe_upgrade() on `init`, possibly
		// before register_status() has run. Register first so the write below
		// lands on a known status for every hook that reads it.
		$this->register_status();

		// get_posts() already runs with suppress_filters on (its default), so
		// no other plugin's query filter can hide a flagged job from this pass.
		$ids = get_posts(
			array(
				'post_type'      => JobPostType::POST_TYPE,
				'post_status'    => array( 'publish', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => self::FLAG, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time upgrade pass over the flagged sample set (three jobs per seed).
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
			)
		);

		$moved = array();
		foreach ( array_map( 'intval', $ids ) as $job_id ) {
			if ( self::set_status( $job_id, self::STATUS ) ) {
				$moved[] = $job_id;
			}
		}

		// An owner may have edited a sample job into a role they meant to keep
		// live (1.1.2 had no other way to adopt one). It is hidden all the
		// same, because the flag is the only record and a public sample is
		// the bug; but the Status tab names every job moved, and publishing
		// one makes it a real job again (adopt_on_publish()).
		if ( array() !== $moved ) {
			$known = array_map( 'intval', (array) vakanssi_option( self::HIDDEN_OPTION, array() ) );
			vakanssi_update_option( self::HIDDEN_OPTION, array_values( array_unique( array_merge( $known, $moved ) ) ) );
		}

		return count( $moved );
	}

	/**
	 * Change a job's status through wp_update_post(), so the hooks a page cache
	 * listens to fire, without re-filtering its content.
	 *
	 * The update runs the title and content back through kses as the
	 * CURRENT user. The upgrade runs on whatever request comes first (a
	 * visitor, cron), and a multisite site admin never has unfiltered_html, so
	 * an embed or form an editor had put in the job would be removed by a
	 * status change nobody made. Rather than switching kses off (which would
	 * have to put back exactly what this request had, comment filters
	 * included), {@see keep_stored_fields()} hands the stored title, content
	 * and excerpt back to the write: only the status changes.
	 *
	 * @param int    $job_id Job id.
	 * @param string $status New status.
	 * @return bool Whether the status changed.
	 */
	public static function set_status( $job_id, $status ) {
		self::$status_only = (int) $job_id;
		try {
			$result = wp_update_post(
				array(
					'ID'          => (int) $job_id,
					'post_status' => $status,
				),
				true
			);
		} finally {
			self::$status_only = 0;
		}

		return ! is_wp_error( $result ) && $result && get_post_status( (int) $job_id ) === $status;
	}

	/**
	 * During {@see set_status()} only: write the job's stored title, content,
	 * excerpt and filtered content back unchanged, instead of the copies the
	 * update re-sanitised for the current user.
	 *
	 * @param array<string, mixed> $data    Slashed post row about to be written.
	 * @param array<string, mixed> $postarr The update's arguments.
	 * @return array<string, mixed>
	 */
	public function keep_stored_fields( $data, $postarr ) {
		if ( ! $this->is_status_only_write( $postarr ) ) {
			return $data;
		}
		$stored = get_post( self::$status_only );

		// One write only. A save_post / transition / after-insert handler that
		// updates the same job in turn is its own write and keeps its fields.
		self::$status_only = 0;

		if ( ! $stored instanceof \WP_Post ) {
			return $data;
		}
		foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered' ) as $field ) {
			$data[ $field ] = wp_slash( (string) $stored->$field );
		}

		return $data;
	}

	/**
	 * During {@see set_status()} only: let the write through even when the
	 * fields re-sanitised for the current user come out empty. wp_insert_post()
	 * runs this check BEFORE wp_insert_post_data, so a job whose title and
	 * content were nothing but markup kses removes (an embed, say) was refused
	 * and stayed public; keep_stored_fields() then writes the stored values.
	 *
	 * @param bool                 $maybe_empty Whether core considers the post empty.
	 * @param array<string, mixed> $postarr     The update's arguments.
	 * @return bool
	 */
	public function allow_empty_for_status_change( $maybe_empty, $postarr ) {
		return $this->is_status_only_write( $postarr ) ? false : $maybe_empty;
	}

	/**
	 * Whether a wp_insert_post() call is set_status()'s own write.
	 *
	 * @param array<string, mixed> $postarr The update's arguments.
	 * @return bool
	 */
	private function is_status_only_write( $postarr ) {
		return self::$status_only > 0
			&& is_array( $postarr )
			&& ! empty( $postarr['ID'] )
			&& (int) $postarr['ID'] === self::$status_only;
	}

	/**
	 * Reading a job in the sample status takes the job-management capability,
	 * whoever wrote it. Core grants `read_post` to a post's author in every
	 * non-public status, so an author who has since lost the capability could
	 * still read the sample over REST or through `[vakanssi_job_details]`.
	 *
	 * @param string[] $caps    Primitive caps core resolved.
	 * @param string   $cap     Capability checked.
	 * @param int      $user_id User id.
	 * @param array    $args    Extra args; [0] is the post id for read_post.
	 * @return string[]
	 */
	public function map_read_cap( $caps, $cap, $user_id, $args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- $user_id is part of the map_meta_cap signature; the capability is checked for that same user by core.
		if ( 'read_post' !== $cap || empty( $args[0] ) ) {
			return $caps;
		}
		// Core accepts a post object or an id here; a revision is read as its
		// parent, so a sample job's revisions are guarded the same way.
		$post = get_post( $args[0] );
		if ( $post instanceof \WP_Post && 'revision' === $post->post_type && $post->post_parent ) {
			$post = get_post( $post->post_parent );
		}
		if ( ! $post instanceof \WP_Post || JobPostType::POST_TYPE !== $post->post_type || self::STATUS !== $post->post_status ) {
			return $caps;
		}

		return array( Capabilities::MANAGE_JOBS );
	}

	/**
	 * Drop Quick Edit from sample jobs in the jobs list. Its status menu has no
	 * entry for the sample status, so it falls back to the first option and a
	 * quick title fix would publish the job without anyone choosing to.
	 *
	 * @param array<string, string> $actions Row actions.
	 * @param \WP_Post              $post    Post.
	 * @return array<string, string>
	 */
	public function row_actions( $actions, $post ) {
		if ( $post instanceof \WP_Post && JobPostType::POST_TYPE === $post->post_type && self::STATUS === $post->post_status ) {
			unset( $actions['inline hide-if-no-js'] );
		}

		return $actions;
	}
}
