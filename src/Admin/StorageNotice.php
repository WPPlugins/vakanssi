<?php
/**
 * The candidate-file storage notice, sized to what is at stake.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Modules\Intake\CaptureService;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\SampleJobs;
use Vakanssi\Security\Capabilities;
use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the site owner is told when the storage folder is not confirmed
 * blocked from direct download, and the actions that fix it.
 *
 * The same server answer means two different things. Before any job takes
 * applications and before any CV is stored, nothing can leak yet: the notice
 * is a yellow setup step the owner may put off for a week. Once a job can
 * take an upload, or a candidate file exists, it is a live exposure: red,
 * never dismissible, and no snooze hides it ({@see files_at_stake()}).
 *
 * Every surface that reports it reads one answer, {@see state()}: this
 * notice, the job editor's notice, Site Health, the Tools status card, the
 * Hiring HQ checklist and the setup wizard's receipt, so no two screens
 * disagree about the severity.
 */
final class StorageNotice {

	/**
	 * User meta: blog id => time until which the pre-launch notice is hidden.
	 * Keyed by site, because user meta is shared by every site of a network.
	 */
	const SNOOZE_META = 'vakanssi_storage_notice_snoozed';

	/**
	 * Admin-post action and nonce action of "Remind me later".
	 */
	const SNOOZE_ACTION = 'vakanssi_storage_snooze';

	/**
	 * Admin-post action and nonce action of "Check again"
	 * ({@see Admin::handle_storage_recheck()}).
	 */
	const RECHECK_ACTION = 'vakanssi_storage_recheck';

	/**
	 * How long "Remind me later" hides the pre-launch notice.
	 */
	const SNOOZE_SECONDS = 7 * DAY_IN_SECONDS;

	/**
	 * Transient prefix (per site, plus the user id) holding the result of the
	 * user's last "Check again", shown once on the next screen.
	 */
	const RESULT_TRANSIENT = 'vakanssi_storage_check_';

	/**
	 * Jobs read per query while looking for one that takes applications.
	 */
	const JOB_BATCH = 100;

	/**
	 * The answers {@see state()} gives.
	 */
	const STATE_INVALID          = 'invalid';
	const STATE_PROTECTED        = 'protected';
	const STATE_SETUP_EXPOSED    = 'setup-exposed';
	const STATE_SETUP_UNVERIFIED = 'setup-unverified';
	const STATE_LIVE_EXPOSED     = 'live-exposed';
	const STATE_LIVE_UNVERIFIED  = 'live-unverified';

	/**
	 * Query arguments a screen reads once to print a result ("Setup
	 * complete", "Settings saved", a bulk or import outcome) or to open
	 * something one time. "Check again" and "Remind me later" return to the
	 * screen they were posted from without them, so the message is not shown
	 * a second time. Every one-shot argument the plugin's screens read (grep
	 * of `$_GET[...]` in src/), plus core's own.
	 */
	const ONE_SHOT_ARGS = array(
		// The plugin's.
		'vakanssi_welcome',
		'vakanssi-sample-removed',
		'vakanssi-permalink-fixed',
		'vakanssi-email-test',
		'vakanssi-compat-test',
		'vakanssi-reset',
		'vakanssi-storage-recheck',
		'vakanssi_unavailable',
		'vakanssi_assigned',
		'vakanssi_emailed',
		'vakanssi_applied',
		'vakanssi_add',
		'vakanssi_batch',
		'vakanssi-dismiss-legacy-block-archive',
		'vakanssi-dismiss-legacy-block-job-pages',
		'hp_notice',
		'hp_error',
		'hp_retry',
		'hp_failed',
		'hp_count',
		'removed-candidates',
		'removed-apps',
		'storage-remaining',
		'moved',
		'deleted',
		'delete_retained',
		'delete_storage',
		'tagged',
		'attached',
		'stages',
		'notice',
		'error',
		'test',
		'menu',
		'recheck',
		'importing',
		'import_error',
		'csv_done',
		'csv_error',
		'csv_created',
		'csv_skipped',
		'bulk_error',
		'bulk_skipped',
		'bulk_retained',
		'bulk_missing',
		'bulk_already',
		'add_error',
		'_wpnonce',
		// Core's.
		'updated',
		'settings-updated',
		'message',
		'activated',
		'trashed',
		'untrashed',
		'locked',
		'skipped',
		'ids',
	);

	/**
	 * Script handle of the job editor's notice ({@see enqueue_editor_notice()}).
	 */
	const EDITOR_HANDLE = 'vakanssi-storage-editor-notice';

	/**
	 * Counter that keeps element ids unique when the action block renders
	 * twice on one screen (the notice and the Tools status card).
	 *
	 * @var int
	 */
	private static $renders = 0;

	/**
	 * The one answer every surface reports: the location is unusable, the
	 * folder is protected, or it is not, before launch (nothing at stake yet)
	 * or live, measured exposed or not confirmed.
	 *
	 * @param ProtectedStorage $storage Storage service.
	 * @return string One of the STATE_* constants of this class.
	 */
	public static function state( ProtectedStorage $storage ) {
		if ( ! $storage->has_valid_location() ) {
			return self::STATE_INVALID;
		}
		if ( self::is_protected( $storage ) ) {
			return self::STATE_PROTECTED;
		}

		$exposed = $storage->is_http_exposed();
		if ( self::files_at_stake( $storage ) ) {
			return $exposed ? self::STATE_LIVE_EXPOSED : self::STATE_LIVE_UNVERIFIED;
		}

		return $exposed ? self::STATE_SETUP_EXPOSED : self::STATE_SETUP_UNVERIFIED;
	}

	/**
	 * Whether a candidate file could be exposed right now: at least one
	 * candidate file is stored, or a job can take an upload.
	 *
	 * Evaluated on every call, never cached, so the first published job turns
	 * the notice red on the very next screen load.
	 *
	 * @param ProtectedStorage $storage Storage service.
	 * @return bool
	 */
	public static function files_at_stake( ProtectedStorage $storage ) {
		if ( ( new FileRepository() )->has_any() ) {
			return true;
		}

		// A file on disk with no row (a write the database never recorded)
		// is still a candidate's file.
		if ( $storage->holds_candidate_files() ) {
			return true;
		}

		return self::a_job_can_take_files();
	}

	/**
	 * Whether any job can take a file upload, now or without anyone acting.
	 *
	 * The public apply endpoint is the only anonymous path that stores a
	 * file, and it refuses every job {@see CaptureService::job_closed()}
	 * closes before a byte is stored. So a published job counts unless that
	 * same gate closes it (expired, unless `vakanssi/intake/block_expired_jobs`
	 * keeps it open; an external apply address; sample content; the
	 * `vakanssi/intake/enabled` switch). Counted on purpose although the gate
	 * reads them as closed:
	 *
	 * - a password-protected job, which takes applications from every
	 *   visitor who has the password;
	 * - a scheduled job, which WordPress publishes on its own at the set
	 *   time, possibly while nobody looks at a Vakanssi screen;
	 * - every job while the Application Intake module is off: switching it
	 *   back on is one click, and the notice should not wait for it.
	 *
	 * Drafts, pending and private jobs do not count: the endpoint refuses
	 * them, and making one public takes a staff action, after which the next
	 * screen load reads the new state.
	 *
	 * @return bool
	 */
	private static function a_job_can_take_files() {
		if ( self::first_job_that_takes_files(
			array(
				'post_status' => 'publish',
				'meta_query'  => self::closed_jobs_excluded(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- excludes in SQL the jobs that are certainly closed, so a site with thousands of them does not load each one; the gate still decides every job left.
			)
		) ) {
			return true;
		}

		// Scheduled jobs count as they are (see above); there are rarely any.
		return self::first_job_that_takes_files( array( 'post_status' => 'future' ) );
	}

	/**
	 * A meta query that leaves out only published jobs the gate certainly
	 * closes, so they are never loaded. Conservative: anything it cannot be
	 * sure of stays in, and {@see CaptureService::job_closed()} decides.
	 *
	 * - An external apply address (any non-empty value): the gate refuses it.
	 * - A strict Y-m-d closing date more than two days ago, and only while
	 *   nothing filters `vakanssi/intake/block_expired_jobs` (the filter is
	 *   per job, so with any callback every job goes to the gate). Two days
	 *   covers the end of that day in any site timezone
	 *   ({@see \Vakanssi\Modules\Jobs\JobFields::closing_timestamp()}).
	 *   No date, an empty one, or one in another format stays in.
	 *
	 * @return array<int|string, mixed>
	 */
	private static function closed_jobs_excluded() {
		$query = array(
			'relation' => 'AND',
			array(
				'relation' => 'OR',
				array(
					'key'     => JobFields::META_APPLY_URL,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => JobFields::META_APPLY_URL,
					'value'   => '',
					'compare' => '=',
				),
			),
		);

		if ( ! has_filter( 'vakanssi/intake/block_expired_jobs' ) ) {
			$query[] = array(
				'relation' => 'OR',
				array(
					'key'     => JobFields::META_VALID_THROUGH,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => JobFields::META_VALID_THROUGH,
					'value'   => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
					'compare' => 'NOT REGEXP',
				),
				array(
					'key'     => JobFields::META_VALID_THROUGH,
					'value'   => gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ),
					'compare' => '>=',
				),
			);
		}

		return $query;
	}

	/**
	 * Read jobs in batches, newest first, and stop at the first one that can
	 * take an upload. Whole posts with their meta primed, so the gate reads
	 * both from memory (ids alone cost a query per job); and each batch that
	 * held no open job is dropped from the object cache, so a long scan does
	 * not keep thousands of jobs in memory. The batch with the open job stays
	 * cached: the screen usually lists those jobs next. get_posts() runs no `posts_*` query
	 * filters by default, so another plugin cannot hide a job from the scan.
	 *
	 * @param array<string, mixed> $query Query arguments for this scan.
	 * @return bool
	 */
	private static function first_job_that_takes_files( array $query ) {
		$offset = 0;

		do {
			$jobs = get_posts(
				array_merge(
					array(
						'post_type'              => JobPostType::POST_TYPE,
						'posts_per_page'         => self::JOB_BATCH,
						'offset'                 => $offset,
						'orderby'                => 'ID',
						'order'                  => 'DESC',
						'no_found_rows'          => true,
						'update_post_meta_cache' => true,
						'update_post_term_cache' => false,
					),
					$query
				)
			);

			foreach ( $jobs as $job ) {
				if ( $job instanceof \WP_Post && self::job_can_take_files( $job ) ) {
					return true;
				}
			}
			foreach ( $jobs as $job ) {
				if ( $job instanceof \WP_Post ) {
					wp_cache_delete( $job->ID, 'posts' );
					wp_cache_delete( $job->ID, 'post_meta' );
				}
			}

			$offset += self::JOB_BATCH;
			$more    = self::JOB_BATCH === count( $jobs );
		} while ( $more );

		return false;
	}

	/**
	 * One job's answer for {@see a_job_can_take_files()}.
	 *
	 * Asked the way a visitor who has the job's password would be answered:
	 * the gate checks the password before the closing date and the external
	 * apply address, so a password answer alone would count an expired or
	 * external-only password job. Every other check is the gate's own.
	 *
	 * @param \WP_Post $post Job.
	 * @return bool
	 */
	private static function job_can_take_files( \WP_Post $post ) {
		if ( SampleJobs::is_sample( $post ) ) {
			return false;
		}

		if ( 'future' === $post->post_status ) {
			return true;
		}

		return null === CaptureService::job_closed( $post->ID, true, true );
	}

	/**
	 * Whether the folder is safe: outside the web root, or the HTTP check
	 * confirmed the deny rule works.
	 *
	 * @param ProtectedStorage $storage Storage service.
	 * @return bool
	 */
	public static function is_protected( ProtectedStorage $storage ) {
		return $storage->has_valid_location() && ( $storage->is_outside_web_root() || $storage->is_http_verified() );
	}

	/**
	 * Whether the user put the pre-launch notice off on this site.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public static function is_snoozed( $user_id ) {
		$until = get_user_meta( (int) $user_id, self::SNOOZE_META, true );
		$blog  = get_current_blog_id();

		return is_array( $until ) && isset( $until[ $blog ] ) && (int) $until[ $blog ] > time();
	}

	/**
	 * Put the pre-launch notice off for {@see SNOOZE_SECONDS} on this site.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function snooze( $user_id ) {
		$until = get_user_meta( (int) $user_id, self::SNOOZE_META, true );
		$until = is_array( $until ) ? $until : array();

		$until[ get_current_blog_id() ] = time() + self::SNOOZE_SECONDS;

		update_user_meta( (int) $user_id, self::SNOOZE_META, $until );
	}

	/**
	 * Keep the result of a "Check again" for the user's next screen.
	 *
	 * @param int    $user_id User id.
	 * @param string $state   One of the ProtectedStorage::STATE_* constants.
	 * @return void
	 */
	public static function remember_result( $user_id, $state ) {
		set_transient( self::RESULT_TRANSIENT . (int) $user_id, (string) $state, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * The kept "Check again" result, once: reading it removes it.
	 *
	 * @param int $user_id User id.
	 * @return string A STATE_* constant, or '' when there is none.
	 */
	private static function take_result( $user_id ) {
		$key   = self::RESULT_TRANSIENT . (int) $user_id;
		$state = get_transient( $key );
		if ( false === $state ) {
			return '';
		}
		delete_transient( $key );

		return (string) $state;
	}

	/**
	 * Where the checklist and the wizard send the owner: the System status
	 * card, which carries the same actions as the notice.
	 *
	 * @return string
	 */
	public static function status_url() {
		return admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-tools&tab=status#card-system-status' );
	}

	/**
	 * Print the notice for a valid storage location. The caller has checked
	 * the user, the screen and the location, and refreshed a stale check.
	 *
	 * @param ProtectedStorage $storage Storage service.
	 * @return void
	 */
	public static function render( ProtectedStorage $storage ) {
		$user_id = get_current_user_id();
		$result  = self::take_result( $user_id );
		$state   = self::state( $storage );

		if ( self::STATE_PROTECTED === $state || self::STATE_INVALID === $state ) {
			if ( '' !== $result ) {
				echo '<div class="notice notice-success"><p>'
					. esc_html__( 'Vakanssi checked again: candidate files are blocked from direct download.', 'vakanssi' )
					. '</p></div>';
			}
			return;
		}

		$live = self::is_live( $state );

		if ( ! $live && self::is_snoozed( $user_id ) ) {
			// Put off on purpose, but a check the user just asked for still
			// gets its answer.
			if ( '' !== $result ) {
				echo '<div class="notice notice-warning"><p>' . esc_html( self::result_line( $result ) ) . '</p></div>';
			}
			return;
		}

		// A confirmed exposure with something at stake is an error; a check
		// that could not run is a warning; and before anything can be stored
		// either one is a setup step. None of them overstates what it knows.
		if ( self::STATE_LIVE_EXPOSED === $state ) {
			$class   = 'notice notice-error';
			$heading = __( 'Vakanssi: uploaded CV files can be downloaded directly', 'vakanssi' );
			$body    = __( 'The folder holding candidate CVs answered a direct web request, so uploaded CVs can be downloaded by anyone who guesses a file name. Add the server rule below to block it.', 'vakanssi' );
		} elseif ( self::STATE_LIVE_UNVERIFIED === $state ) {
			$class   = 'notice notice-warning';
			$heading = __( 'Vakanssi: protect uploaded CV files', 'vakanssi' );
			$body    = __( 'Vakanssi could not confirm that candidate CVs are blocked from direct download: either the site cannot request its own URLs, or the folder answered "not found" instead of "forbidden". Add the server rule below (it answers "forbidden").', 'vakanssi' );
		} else {
			$class   = 'notice notice-warning';
			$heading = __( 'Vakanssi: one server setting to finish before you accept applications', 'vakanssi' );
			$body    = self::STATE_SETUP_EXPOSED === $state
				? __( 'Your web server hands out files from the folder where Vakanssi will keep applicants\' CVs. Nothing is exposed yet, because no job takes applications and no CV is stored. Add the server rule below, or send the note to your host, before you publish your first job.', 'vakanssi' )
				: __( 'Vakanssi could not confirm that your web server blocks direct downloads from the folder where it will keep applicants\' CVs. Nothing is exposed yet, because no job takes applications and no CV is stored. Add the server rule below, or send the note to your host, before you publish your first job.', 'vakanssi' );
		}

		echo '<div class="' . esc_attr( $class ) . ' vakanssi-storage-notice" data-vakanssi-storage="' . esc_attr( $state ) . '">';
		echo '<p><strong>' . esc_html( $heading ) . '</strong> ' . esc_html( $body ) . '</p>';
		if ( '' !== $result ) {
			echo '<p>' . esc_html( self::result_line( $result ) ) . '</p>';
		}
		self::render_actions( $storage, ! $live );
		echo '</div>';
	}

	/**
	 * The job editor's notice. The block editor hides every notice printed on
	 * `admin_notices` (its stylesheet hides `#wpbody-content > div` that are
	 * not the editor), so on the screen where the first job is published the
	 * storage notice above would be in the page but invisible. This puts the
	 * same message in the editor's own notice area. The classic editor shows
	 * the regular notice, and `enqueue_block_editor_assets` does not fire
	 * there.
	 *
	 * For a user who can fix it (manage settings), on the job edit screens,
	 * while the folder is not protected. The script turns the notice red the
	 * moment the job is published or scheduled ({@see files_at_stake()}
	 * counts both), without waiting for a reload. Before launch it honours
	 * "Remind me later" as the screen notice does; once live it does not.
	 *
	 * @return void
	 */
	public static function enqueue_editor_notice() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || JobPostType::POST_TYPE !== $screen->post_type ) {
			return;
		}

		$storage = vakanssi()->get( 'storage' );
		if ( ! $storage->has_valid_location() ) {
			return;
		}
		// Refresh a stale check for the site owner, as the screen notice does.
		$storage->ensure();
		$state = self::state( $storage );
		if ( self::STATE_PROTECTED === $state ) {
			return;
		}

		$script = VAKANSSI_PLUGIN_DIR . 'assets/js/storage-editor-notice.js';
		if ( ! file_exists( $script ) ) {
			return;
		}
		wp_enqueue_script( self::EDITOR_HANDLE, VAKANSSI_PLUGIN_URL . 'assets/js/storage-editor-notice.js', array( 'wp-data', 'wp-notices', 'wp-editor' ), (string) filemtime( $script ), true );

		$data = array(
			'state'    => $state,
			'exposed'  => $storage->is_http_exposed(),
			// "Remind me later" holds here too, before launch only: the
			// script ignores it once the job is published or scheduled.
			'snoozed'  => self::is_snoozed( get_current_user_id() ),
			'messages' => array(
				'setupExposed'    => __( 'One server setting to finish before you accept applications: your web server hands out files from the folder where applicants\' CVs will be kept. Add the server rule before you publish this job.', 'vakanssi' ),
				'setupUnverified' => __( 'One server setting to finish before you accept applications: Vakanssi could not confirm that applicants\' CVs will be blocked from direct download. Add the server rule before you publish this job.', 'vakanssi' ),
				'liveExposed'     => __( 'CVs can be downloaded directly right now: the folder holding them answers direct web requests, and this site takes applications or already holds CVs. Add the server rule now.', 'vakanssi' ),
				'liveUnverified'  => __( 'Vakanssi could not confirm that uploaded CVs are blocked from direct download. Add the server rule, then check again.', 'vakanssi' ),
			),
			'action'   => array(
				'label' => __( 'Protect candidate files', 'vakanssi' ),
				'url'   => self::status_url(),
			),
		);
		// wp_localize_script() turns the top-level `exposed` into '1' or '';
		// the script reads it as truthy, never compares it to true.
		wp_localize_script( self::EDITOR_HANDLE, 'vakanssiStorageEditorNotice', $data );
	}

	/**
	 * Whether a {@see state()} answer has something at stake.
	 *
	 * @param string $state A STATE_* constant of this class.
	 * @return bool
	 */
	public static function is_live( $state ) {
		return self::STATE_LIVE_EXPOSED === $state || self::STATE_LIVE_UNVERIFIED === $state;
	}

	/**
	 * The one-line answer to "Check again", for a folder still not protected.
	 *
	 * @param string $state A STATE_* constant.
	 * @return string
	 */
	private static function result_line( $state ) {
		if ( ProtectedStorage::STATE_EXPOSED === $state ) {
			return __( 'Checked again just now: the folder still answers direct web requests.', 'vakanssi' );
		}
		if ( ProtectedStorage::STATE_PROTECTED === $state ) {
			return __( 'Vakanssi checked again: candidate files are blocked from direct download.', 'vakanssi' );
		}

		return __( 'Checked again just now: Vakanssi still could not confirm the folder is blocked.', 'vakanssi' );
	}

	/**
	 * The actions every unprotected state offers: copy the rule, copy a note
	 * for the host, check again, and (before anything is at stake) remind me
	 * later. Shared by the notice and the Tools status card.
	 *
	 * Works without JavaScript: the two copy buttons stay hidden (an inline
	 * style, which core's `.button` display rule cannot override) until the
	 * script shows them, and the rule and the note are in disclosure
	 * widgets that open without it. Check again and Remind me later are
	 * plain form posts.
	 *
	 * @param ProtectedStorage $storage   Storage service.
	 * @param bool             $snooze    Offer "Remind me later".
	 * @param bool             $on_status On the Tools status card, where the
	 *                                    button names what it checks among
	 *                                    the card's other rows.
	 * @return void
	 */
	public static function render_actions( ProtectedStorage $storage, $snooze = false, $on_status = false ) {
		++self::$renders;
		$suffix  = '-' . self::$renders;
		$snippet = $storage->nginx_snippet();
		$note    = self::host_note( $storage );

		$script = VAKANSSI_PLUGIN_DIR . 'assets/js/storage-notice.js';
		if ( file_exists( $script ) ) {
			wp_enqueue_script( 'vakanssi-storage-notice', VAKANSSI_PLUGIN_URL . 'assets/js/storage-notice.js', array(), (string) filemtime( $script ), true );
		}

		$copied = __( 'Copied to clipboard.', 'vakanssi' );
		$failed = __( 'Could not copy. Select the text and copy manually.', 'vakanssi' );
		?>
		<div class="vakanssi-storage-actions" style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:8px 0;">
			<?php if ( '' !== $snippet ) : ?>
				<button type="button" class="button button-primary" style="display:none" data-vakanssi-copy="<?php echo esc_attr( 'vakanssi-storage-rule' . $suffix ); ?>" data-vakanssi-copy-status="<?php echo esc_attr( 'vakanssi-storage-copied' . $suffix ); ?>" data-copied="<?php echo esc_attr( $copied ); ?>" data-failed="<?php echo esc_attr( $failed ); ?>"><?php esc_html_e( 'Copy rule', 'vakanssi' ); ?></button>
			<?php endif; ?>
			<button type="button" class="button" style="display:none" data-vakanssi-copy="<?php echo esc_attr( 'vakanssi-storage-note' . $suffix ); ?>" data-vakanssi-copy-status="<?php echo esc_attr( 'vakanssi-storage-copied' . $suffix ); ?>" data-copied="<?php echo esc_attr( $copied ); ?>" data-failed="<?php echo esc_attr( $failed ); ?>"><?php esc_html_e( 'Copy a note for your host', 'vakanssi' ); ?></button>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::RECHECK_ACTION ); ?>" />
				<?php wp_nonce_field( self::RECHECK_ACTION ); ?>
				<button type="submit" class="button"><?php echo esc_html( $on_status ? __( 'Check storage again', 'vakanssi' ) : __( 'Check again', 'vakanssi' ) ); ?></button>
			</form>
			<?php if ( $snooze ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::SNOOZE_ACTION ); ?>" />
					<?php wp_nonce_field( self::SNOOZE_ACTION ); ?>
					<button type="submit" class="button-link"><?php esc_html_e( 'Remind me later', 'vakanssi' ); ?></button>
				</form>
				<span class="description"><?php esc_html_e( 'Hides this for 7 days. It comes back as soon as a job takes applications.', 'vakanssi' ); ?></span>
			<?php endif; ?>
			<a href="<?php echo esc_url( vakanssi_docs_url( 'security/server-compatibility' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Read the server compatibility guide', 'vakanssi' ); ?></a>
			<span id="<?php echo esc_attr( 'vakanssi-storage-copied' . $suffix ); ?>" role="status" aria-live="polite"></span>
		</div>
		<?php if ( '' !== $snippet ) : ?>
			<details>
				<summary><?php esc_html_e( 'Show the server rule', 'vakanssi' ); ?></summary>
				<pre id="<?php echo esc_attr( 'vakanssi-storage-rule' . $suffix ); ?>" style="overflow:auto"><?php echo esc_html( $snippet ); ?></pre>
			</details>
		<?php endif; ?>
		<details>
			<summary><?php esc_html_e( 'Show the note for your host', 'vakanssi' ); ?></summary>
			<textarea id="<?php echo esc_attr( 'vakanssi-storage-note' . $suffix ); ?>" class="large-text code" rows="14" readonly><?php echo esc_textarea( $note ); ?></textarea>
		</details>
		<?php
	}

	/**
	 * A plain-text note the site owner can paste into a support ticket: what
	 * to block, where it is, the rule, and the guide. Names the folder and
	 * its address, which the host already knows, and nothing about any
	 * candidate or account.
	 *
	 * @param ProtectedStorage $storage Storage service.
	 * @return string
	 */
	public static function host_note( ProtectedStorage $storage ) {
		$snippet = $storage->nginx_snippet();
		$url     = $storage->folder_url();

		$lines   = array();
		$lines[] = __( 'Hello,', 'vakanssi' );
		$lines[] = '';
		$lines[] = __( 'My WordPress site uses the Vakanssi plugin to take job applications. It keeps applicants\' CV files in one folder, and that folder must not be reachable from the web.', 'vakanssi' );
		$lines[] = '';
		/* translators: %s: absolute path of the storage folder on the server. */
		$lines[] = sprintf( __( 'Folder on the server: %s', 'vakanssi' ), wp_normalize_path( (string) $storage->base_dir() ) );
		if ( '' !== $url ) {
			/* translators: %s: web address of the storage folder. */
			$lines[] = sprintf( __( 'Web address of the folder: %s', 'vakanssi' ), $url );
		}
		$lines[] = '';
		$lines[] = $storage->is_http_exposed()
			? __( 'Right now the folder answers direct web requests, so a file in it can be downloaded by anyone who knows its address.', 'vakanssi' )
			: __( 'The plugin could not confirm that direct web requests to the folder are blocked.', 'vakanssi' );
		$lines[] = __( 'Please block every direct web request to that folder, so it answers "403 Forbidden". The plugin hands the files to signed-in staff itself, reading them from disk, so this breaks nothing on the site.', 'vakanssi' );
		if ( '' !== $snippet ) {
			$lines[] = '';
			$lines[] = __( 'On Nginx, this rule in the site\'s server block does it:', 'vakanssi' );
			$lines[] = '';
			$lines[] = $snippet;
		}
		$lines[] = '';
		$lines[] = __( 'On Apache, the folder already holds an .htaccess file that denies access; please check that .htaccess files are allowed to apply there.', 'vakanssi' );
		$lines[] = '';
		/* translators: %s: address of the server compatibility guide. */
		$lines[] = sprintf( __( 'Guide: %s', 'vakanssi' ), vakanssi_docs_url( 'security/server-compatibility' ) );
		$lines[] = '';
		$lines[] = __( 'Thank you.', 'vakanssi' );

		return implode( "\n", $lines );
	}
}
