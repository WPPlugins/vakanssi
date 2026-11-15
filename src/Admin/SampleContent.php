<?php
/**
 * Sample content: seed and remove demo jobs, candidates, and applications.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\SampleJobs;
use Vakanssi\Modules\Pipeline\ApplicationService;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\EmailIdentity;
use Vakanssi\Support\Transaction;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Seeds optional demo content (3 jobs, 7 candidates spread across the
 * pipeline) from the setup wizard, and removes it again in one click.
 *
 * Seeding writes through the repositories directly — NOT through
 * CaptureService::capture() — because the email module listens on
 * `vakanssi/application/created` and would send a confirmation to every
 *
 * @example.com candidate plus recruiter notifications during setup. Direct
 * inserts also allow staggered `created_at` values so the board looks lived-in.
 *
 * Everything created is flagged (post meta on jobs, an application_meta row on
 * applications, recorded candidate ids in an option), and removal deletes only
 * flagged rows: candidates are additionally kept whenever they still have a
 * non-sample application, and a sample job is kept (as a draft, no longer
 * flagged) whenever an application that is not sample content points at it,
 * so real data is structurally unreachable.
 *
 * Sample jobs are created in {@see SampleJobs::STATUS}, never published:
 * visitors, crawlers and the public apply endpoint never see them, while staff
 * can preview them on the careers page. See SampleJobs for why.
 */
final class SampleContent {

	/**
	 * Post meta flag on sample jobs (the same key as {@see SampleJobs::FLAG}).
	 */
	const JOB_FLAG = SampleJobs::FLAG;

	/**
	 * application_meta key flagging sample applications.
	 */
	const APP_FLAG = '_demo';

	/**
	 * Option (vakanssi_ prefixed via helpers) recording sample candidate ids.
	 */
	const OPTION = 'sample_content';

	/**
	 * admin-post action for the one-click removal.
	 */
	const ACTION = 'vakanssi_remove_sample';

	/**
	 * Transient (suffixed with the user id) carrying the ids of the sample jobs
	 * the last removal kept, from the admin-post handler to the Status tab
	 * notice the redirect lands on.
	 */
	const KEPT_TRANSIENT = 'vakanssi_sample_kept_';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_remove' ) );
		add_filter( 'display_post_states', array( $this, 'mark_sample_state' ), 10, 2 );
	}

	/**
	 * Whether any sample content is currently installed.
	 *
	 * @return bool
	 */
	public function exists() {
		if ( array() !== $this->sample_job_ids() ) {
			return true;
		}

		return array() !== ( new ApplicationMetaRepository() )->application_ids_with( self::APP_FLAG );
	}

	/**
	 * Whether at least one active application is not sample content.
	 *
	 * Half of "is this site hiring for real" (Admin::site_is_operating()); the
	 * other half, a published job that is not sample content, is already
	 * answered by the Getting-started checklist. A real visitor who applies to
	 * a sample job counts here, because the job is the half that is missing.
	 *
	 * @return bool
	 */
	public function has_real_active_application() {
		global $wpdb;

		$real_application = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_application_meta; no WordPress API reads plugin tables, and this result must be fresh for this request.
			$wpdb->prepare(
				"SELECT a.id FROM %i a WHERE a.status = 'active' AND NOT EXISTS ( SELECT 1 FROM %i m WHERE m.application_id = a.id AND m.meta_key = %s ) LIMIT 1",
				vakanssi_table( 'applications' ),
				vakanssi_table( 'application_meta' ),
				self::APP_FLAG
			)
		);

		return null !== $real_application;
	}

	/**
	 * Seed the sample dataset. No-op (returning the existing ids) when sample
	 * content is already installed.
	 *
	 * @return array{jobs: int[], candidates: int[], applications: int[]}|\WP_Error
	 */
	public function seed() {
		if ( ! post_type_exists( JobPostType::POST_TYPE ) ) {
			return new \WP_Error( 'vakanssi_no_post_type', __( 'The job post type is not registered.', 'vakanssi' ) );
		}

		$meta_repo = new ApplicationMetaRepository();

		if ( $this->exists() ) {
			$option = (array) vakanssi_option( self::OPTION, array() );

			return array(
				'jobs'         => $this->sample_job_ids(),
				'candidates'   => isset( $option['candidates'] ) ? array_map( 'intval', (array) $option['candidates'] ) : array(),
				'applications' => $meta_repo->application_ids_with( self::APP_FLAG ),
			);
		}

		$stage_service = new StageService();
		$stage_service->ensure_defaults();
		$slots = $this->stage_slots( $stage_service );

		$job_ids = array();
		foreach ( $this->job_definitions() as $definition ) {
			$job_ids[] = $this->insert_job( $definition );
		}

		$candidates      = new CandidateRepository();
		$applications    = new ApplicationRepository();
		$candidate_ids   = array();
		$recorded_ids    = array();
		$application_ids = array();

		foreach ( $this->candidate_definitions() as $definition ) {
			$existing = $candidates->find_by_identity( EmailIdentity::normalize( $definition['email'] ) );

			if ( $existing ) {
				// A real candidate already owns this identity (implausible with
				// @example.com, but possible). Reuse the row and never record it
				// as sample, so removal cannot delete it.
				$candidate_id = (int) $existing['id'];
			} else {
				$candidate_id   = (int) $candidates->upsert_by_identity(
					array(
						'email'      => $definition['email'],
						'first_name' => $definition['first_name'],
						'last_name'  => $definition['last_name'],
						'source'     => $definition['source'],
					)
				);
				$recorded_ids[] = $candidate_id;
			}

			$candidate_ids[] = $candidate_id;

			$slot    = $slots[ $definition['stage'] ];
			$created = gmdate( 'Y-m-d H:i:s', time() - ( $definition['days_ago'] * DAY_IN_SECONDS ) );
			$job_id  = $job_ids[ $definition['job'] ];

			$application_id = (int) $applications->insert(
				array(
					'job_id'          => $job_id,
					'job_title'       => get_the_title( $job_id ),
					'candidate_id'    => $candidate_id,
					'stage_id'        => $slot['id'],
					'status'          => $stage_service->status_for_type( $slot['type'] ),
					'source'          => $definition['source'],
					'payload'         => wp_json_encode( array( 'sample' => true ) ),
					'consent_given'   => 1,
					'consent_basis'   => 'consent',
					'consent_at'      => $created,
					'retention_until' => gmdate( 'Y-m-d H:i:s', time() + ( 24 * MONTH_IN_SECONDS ) ),
					'created_at'      => $created,
				)
			);

			$meta_repo->add( $application_id, self::APP_FLAG, '1' );
			if ( '' !== $definition['cover_letter'] ) {
				$meta_repo->add( $application_id, 'cover_letter', $definition['cover_letter'] );
			}

			$application_ids[] = $application_id;
		}

		// Merge, never rebuild: an option written by an older seed may carry
		// removal-bookkeeping keys that removal still needs, so preserve whatever
		// is already here rather than overwriting it.
		$option = (array) vakanssi_option( self::OPTION, array() );
		vakanssi_update_option(
			self::OPTION,
			array_merge(
				$option,
				array(
					'candidates' => $recorded_ids,
					'seeded_at'  => current_time( 'mysql', true ),
				)
			)
		);

		return array(
			'jobs'         => $job_ids,
			'candidates'   => $candidate_ids,
			'applications' => $application_ids,
		);
	}

	/**
	 * Remove all sample content. Only flagged rows are eligible, sample
	 * candidates survive whenever they still have a non-sample application, and
	 * a sample job survives whenever any application still points at it.
	 *
	 * That last rule is the one a real visitor needs: a sample job used to be
	 * public, someone applied to it for real, and removal force-deleted the job
	 * under their application. A job with an application left after the sample
	 * applications are gone is real data now, so it is kept as a draft and stops
	 * being sample content (the flag goes), and the caller is told which.
	 *
	 * @return array{jobs: int, candidates: int, applications: int, kept_jobs: int[]}
	 */
	public function remove() {
		$counts = array(
			'jobs'         => 0,
			'candidates'   => 0,
			'applications' => 0,
			'kept_jobs'    => array(),
		);

		// 1. Applications first (full GDPR cascade: files, meta, notes, emails…).
		$service = new ApplicationService();
		foreach ( ( new ApplicationMetaRepository() )->application_ids_with( self::APP_FLAG ) as $application_id ) {
			if ( true === $service->delete( $application_id ) ) {
				++$counts['applications'];
			}
		}

		// 2. Candidates recorded at seed time — and only those with zero
		// remaining applications, so a candidate who later applied for a real
		// job is kept.
		$option     = (array) vakanssi_option( self::OPTION, array() );
		$candidates = new CandidateRepository();
		$ids        = isset( $option['candidates'] ) ? array_map( 'intval', (array) $option['candidates'] ) : array();
		foreach ( $ids as $candidate_id ) {
			// The row is locked first, as every candidate delete does, and
			// the "no application" check is in the DELETE itself: read
			// first, an application arriving in between was orphaned. A row
			// already gone (a person deleted it, or an earlier removal did)
			// is not counted as a removal.
			$tx      = new Transaction( 'sample_candidate_delete' );
			$removed = $candidates->lock_existing( $candidate_id ) && 1 === (int) $candidates->delete_if_no_applications( $candidate_id );
			if ( ! $removed ) {
				$tx->rollback();
			} elseif ( $tx->commit() ) {
				++$counts['candidates'];
			}
		}

		// 3. Flagged jobs, re-checked defensively before deletion. The sample
		// applications are gone by now, so any application still pointing at
		// a job is real: keep that job, as a draft, and unflag it.
		foreach ( $this->sample_job_ids() as $job_id ) {
			$post = get_post( $job_id );
			if ( ! $post instanceof \WP_Post || JobPostType::POST_TYPE !== $post->post_type ) {
				continue;
			}
			if ( '1' !== get_post_meta( $job_id, self::JOB_FLAG, true ) ) {
				continue;
			}
			if ( $this->job_has_applications( $job_id ) ) {
				// Kept either way: it is never deleted. Reported as kept only
				// once it really is an ordinary draft; if the status change
				// failed it stays a hidden, flagged sample, and the next
				// removal tries again.
				if ( $this->keep_as_real_job( $post ) ) {
					$counts['kept_jobs'][] = (int) $job_id;
				}
				continue;
			}
			if ( wp_delete_post( $job_id, true ) ) {
				++$counts['jobs'];
			}
		}

		vakanssi_update_option( self::OPTION, false );
		delete_option( 'vakanssi_' . self::OPTION );
		delete_option( 'vakanssi_' . SampleJobs::HIDDEN_OPTION );

		return $counts;
	}

	/**
	 * admin-post wrapper for the one-click removal.
	 *
	 * @return void
	 */
	public function handle_remove() {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Vakanssi content.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$counts = $this->remove();
		$total  = (int) $counts['jobs'] + (int) $counts['applications'];

		// The Status tab names what was kept. Carried in a short-lived per-user
		// transient rather than the redirect URL, so the notice cannot be
		// forged into listing arbitrary posts.
		if ( array() !== $counts['kept_jobs'] ) {
			set_transient( self::KEPT_TRANSIENT . get_current_user_id(), $counts['kept_jobs'], 10 * MINUTE_IN_SECONDS );
		}

		$referer  = wp_get_referer();
		$redirect = $referer ? $referer : admin_url( 'admin.php?page=' . Admin::MENU_SLUG );
		wp_safe_redirect( add_query_arg( 'vakanssi-sample-removed', $total, $redirect ) );
		exit;
	}

	/**
	 * The jobs the current user's last removal kept, once: the transient is
	 * deleted as it is read, so a reload does not repeat the notice. Only ids
	 * that are still jobs.
	 *
	 * @return \WP_Post[]
	 */
	public static function take_kept_jobs() {
		$key = self::KEPT_TRANSIENT . get_current_user_id();
		$ids = get_transient( $key );
		delete_transient( $key );

		$jobs = array();
		foreach ( array_map( 'absint', (array) $ids ) as $job_id ) {
			$post = $job_id ? get_post( $job_id ) : null;
			if ( $post instanceof \WP_Post && JobPostType::POST_TYPE === $post->post_type ) {
				$jobs[] = $post;
			}
		}

		return $jobs;
	}

	/**
	 * Jobs the upgrade to sample-job privacy moved out of public view
	 * ({@see SampleJobs::hide_legacy_sample_jobs()}) that are still sample jobs.
	 *
	 * @return \WP_Post[]
	 */
	public static function jobs_hidden_on_upgrade() {
		$jobs = array();
		foreach ( array_map( 'absint', (array) vakanssi_option( SampleJobs::HIDDEN_OPTION, array() ) ) as $job_id ) {
			$post = $job_id ? get_post( $job_id ) : null;
			if ( $post instanceof \WP_Post && SampleJobs::STATUS === $post->post_status ) {
				$jobs[] = $post;
			}
		}

		return $jobs;
	}

	/**
	 * Whether any application, of any status, points at a job. Unscoped on
	 * purpose: this guards a delete, so it must see every row, not only the
	 * ones the current user's view is scoped to.
	 *
	 * @param int $job_id Job id.
	 * @return bool
	 */
	private function job_has_applications( $job_id ) {
		global $wpdb;

		return null !== $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads plugin tables, and this guards a delete, so it must be fresh.
			$wpdb->prepare(
				'SELECT id FROM %i WHERE job_id = %d LIMIT 1',
				vakanssi_table( 'applications' ),
				(int) $job_id
			)
		);
	}

	/**
	 * Turn a sample job that real people applied to into an ordinary job: a
	 * draft (never public until someone publishes it), no longer flagged, so a
	 * later removal leaves it alone and the jobs list stops calling it sample.
	 *
	 * The flag goes only once the job is no longer in a public or sample
	 * status, so a failed status change can never leave an unflagged job in
	 * the sample status (hidden, and unreachable by a later removal).
	 *
	 * @param \WP_Post $post Job.
	 * @return bool Whether the job is now an ordinary, unflagged job.
	 */
	private function keep_as_real_job( \WP_Post $post ) {
		if ( in_array( $post->post_status, array( SampleJobs::STATUS, 'publish', 'future' ), true )
			&& ! SampleJobs::set_status( $post->ID, 'draft' ) ) {
			return false;
		}
		delete_post_meta( $post->ID, self::JOB_FLAG );

		return true;
	}

	/**
	 * Append a "Sample" post state to flagged jobs in the admin list table.
	 *
	 * @param array<string, string> $states Post states.
	 * @param \WP_Post|null         $post   Post being rendered.
	 * @return array<string, string>
	 */
	public function mark_sample_state( $states, $post ) {
		if ( $post instanceof \WP_Post
			&& JobPostType::POST_TYPE === $post->post_type
			&& '1' === get_post_meta( $post->ID, self::JOB_FLAG, true ) ) {
			$states['vakanssi_sample'] = esc_html__( 'Sample', 'vakanssi' );
		}

		return $states;
	}

	/**
	 * Ids of all flagged sample jobs, any status.
	 *
	 * @return int[]
	 */
	private function sample_job_ids() {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => JobPostType::POST_TYPE,
					// Every registered status, spelled out: 'any' quietly
					// excludes trash, and a trashed sample job must still be
					// found by removal (its question meta dies with it).
					'post_status'    => array_values( get_post_stati() ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_key'       => self::JOB_FLAG, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded sample set, admin-only paths.
					'no_found_rows'  => true,
				)
			)
		);
	}

	/**
	 * Resolve the seeded default stages into named slots.
	 *
	 * Open stages are used in pipeline order; won/lost by type — so renamed or
	 * localized stage names cannot break seeding.
	 *
	 * @param StageService $stages Stage service.
	 * @return array<string, array{id: int, type: string}>
	 */
	private function stage_slots( StageService $stages ) {
		$open = array();
		$won  = null;
		$lost = null;

		foreach ( $stages->for_job( 0 ) as $stage ) {
			$slot = array(
				'id'   => (int) $stage['id'],
				'type' => (string) $stage['type'],
			);
			if ( StageService::TYPE_WON === $stage['type'] ) {
				$won = $won ? $won : $slot;
			} elseif ( StageService::TYPE_LOST === $stage['type'] ) {
				$lost = $lost ? $lost : $slot;
			} else {
				$open[] = $slot;
			}
		}

		$first = $open ? $open[0] : array(
			'id'   => 0,
			'type' => StageService::TYPE_OPEN,
		);

		return array(
			'new'       => $first,
			'in_review' => isset( $open[1] ) ? $open[1] : $first,
			'interview' => isset( $open[2] ) ? $open[2] : $first,
			'offer'     => isset( $open[3] ) ? $open[3] : $first,
			'hired'     => $won ? $won : $first,
			'rejected'  => $lost ? $lost : $first,
		);
	}

	/**
	 * The three sample jobs. Every field passes the Google-for-Jobs rules, so
	 * the staff preview shows a complete job page; they emit no JobPosting
	 * markup only because they are never published. They use the built-in
	 * application form (no external apply URL).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function job_definitions() {
		return array(
			array(
				'title'   => __( 'Senior Product Designer', 'vakanssi' ),
				'content' => '<p>' . __( 'We are looking for a senior product designer to own end-to-end design across our hiring platform, from early discovery and prototyping to polished, accessible interfaces.', 'vakanssi' ) . '</p><p>' . __( 'You will partner closely with engineering and customer teams, run usability sessions, and help shape a design system used by thousands of recruiters every day.', 'vakanssi' ) . '</p>',
				'meta'    => array(
					JobFields::META_WORKPLACE       => 'hybrid',
					JobFields::META_LOCALITY        => 'London',
					JobFields::META_COUNTRY         => 'GB',
					JobFields::META_EMPLOYMENT      => 'FULL_TIME',
					JobFields::META_SALARY_MODE     => 'range',
					JobFields::META_SALARY_MIN      => '55000',
					JobFields::META_SALARY_MAX      => '70000',
					JobFields::META_SALARY_CURRENCY => 'GBP',
					JobFields::META_SALARY_UNIT     => 'YEAR',
					JobFields::META_VALID_THROUGH   => gmdate( 'Y-m-d', time() + 45 * DAY_IN_SECONDS ),
				),
			),
			array(
				'title'   => __( 'Backend Engineer', 'vakanssi' ),
				'content' => '<p>' . __( 'Join a small, senior team building reliable APIs and data pipelines that recruiters depend on. You will design services, review code, and ship to production every week.', 'vakanssi' ) . '</p><p>' . __( 'We value clear written communication, pragmatic engineering, and well-tested code over process. Fully remote across the US, Canada, and the UK.', 'vakanssi' ) . '</p>',
				'meta'    => array(
					JobFields::META_WORKPLACE        => 'remote',
					JobFields::META_REMOTE_COUNTRIES => 'US,CA,GB',
					JobFields::META_EMPLOYMENT       => 'FULL_TIME',
					JobFields::META_SALARY_MODE      => 'range',
					JobFields::META_SALARY_MIN       => '110000',
					JobFields::META_SALARY_MAX       => '140000',
					JobFields::META_SALARY_CURRENCY  => 'USD',
					JobFields::META_SALARY_UNIT      => 'YEAR',
					JobFields::META_VALID_THROUGH    => gmdate( 'Y-m-d', time() + 60 * DAY_IN_SECONDS ),
				),
			),
			array(
				'title'   => __( 'Customer Support Specialist', 'vakanssi' ),
				'content' => '<p>' . __( 'Help our customers succeed: answer product questions, triage issues with engineering, and turn recurring problems into help-center articles.', 'vakanssi' ) . '</p><p>' . __( 'This is an on-site, part-time role at our Austin office with flexible scheduling and a clear path to a full-time position.', 'vakanssi' ) . '</p>',
				'meta'    => array(
					JobFields::META_WORKPLACE       => 'onsite',
					JobFields::META_LOCALITY        => 'Austin',
					JobFields::META_COUNTRY         => 'US',
					JobFields::META_EMPLOYMENT      => 'PART_TIME',
					JobFields::META_SALARY_MODE     => 'exact',
					JobFields::META_SALARY_MIN      => '24',
					JobFields::META_SALARY_CURRENCY => 'USD',
					JobFields::META_SALARY_UNIT     => 'HOUR',
					JobFields::META_VALID_THROUGH   => gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ),
				),
			),
		);
	}

	/**
	 * The seven sample candidates: every stage type covered, staggered ages.
	 * Names/emails are intentionally fake (@example.com) and stay English —
	 * this is throwaway demo data.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function candidate_definitions() {
		return array(
			array(
				'first_name'   => 'Maya',
				'last_name'    => 'Chen',
				'email'        => 'maya.chen@example.com',
				'source'       => 'careers_page',
				'job'          => 0,
				'stage'        => 'new',
				'days_ago'     => 1,
				'cover_letter' => '',
			),
			array(
				'first_name'   => 'Daniel',
				'last_name'    => 'Okafor',
				'email'        => 'daniel.okafor@example.com',
				'source'       => 'linkedin',
				'job'          => 1,
				'stage'        => 'new',
				'days_ago'     => 2,
				'cover_letter' => '',
			),
			array(
				'first_name'   => 'Sofia',
				'last_name'    => 'Rossi',
				'email'        => 'sofia.rossi@example.com',
				'source'       => 'referral',
				'job'          => 0,
				'stage'        => 'in_review',
				'days_ago'     => 4,
				'cover_letter' => 'I have led design systems at two B2B SaaS companies and would love to bring that experience to your hiring platform.',
			),
			array(
				'first_name'   => 'James',
				'last_name'    => 'Whitfield',
				'email'        => 'james.whitfield@example.com',
				'source'       => 'careers_page',
				'job'          => 1,
				'stage'        => 'interview',
				'days_ago'     => 6,
				'cover_letter' => '',
			),
			array(
				'first_name'   => 'Priya',
				'last_name'    => 'Sharma',
				'email'        => 'priya.sharma@example.com',
				'source'       => 'linkedin',
				'job'          => 1,
				'stage'        => 'offer',
				'days_ago'     => 9,
				'cover_letter' => 'Eight years of PHP and Go, currently maintaining a queue system that processes forty million jobs a day.',
			),
			array(
				'first_name'   => 'Lucas',
				'last_name'    => 'Meyer',
				'email'        => 'lucas.meyer@example.com',
				'source'       => 'indeed',
				'job'          => 2,
				'stage'        => 'hired',
				'days_ago'     => 12,
				'cover_letter' => '',
			),
			array(
				'first_name'   => 'Amara',
				'last_name'    => 'Diallo',
				'email'        => 'amara.diallo@example.com',
				'source'       => 'careers_page',
				'job'          => 2,
				'stage'        => 'rejected',
				'days_ago'     => 14,
				'cover_letter' => '',
			),
		);
	}

	/**
	 * Insert one flagged sample job.
	 *
	 * @param array<string, mixed> $definition Job definition.
	 * @return int Job id.
	 */
	private function insert_job( array $definition ) {
		// Never 'publish': a sample job lives in the non-public sample status,
		// which keeps it off the careers page, out of search and Google for
		// Jobs, and out of the public apply endpoint (SampleJobs).
		$job_id = wp_insert_post(
			array(
				'post_type'    => JobPostType::POST_TYPE,
				'post_status'  => SampleJobs::STATUS,
				'post_title'   => $definition['title'],
				'post_content' => $definition['content'],
			)
		);

		foreach ( $definition['meta'] as $key => $value ) {
			update_post_meta( $job_id, $key, $value );
		}
		update_post_meta( $job_id, self::JOB_FLAG, '1' );

		return (int) $job_id;
	}
}
