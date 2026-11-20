<?php
/**
 * Sample content: seed and remove demo jobs, candidates, and applications.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Database\Repositories\ActivityRepository;
use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Database\Repositories\InterviewRepository;
use Vakanssi\Database\Repositories\NoteRepository;
use Vakanssi\Database\Repositories\StageEventRepository;
use Vakanssi\Modules\Email\EmailTemplates;
use Vakanssi\Modules\Email\Mailer;
use Vakanssi\Modules\Email\Notifications;
use Vakanssi\Modules\Import\Sources\AbstractSource;
use Vakanssi\Modules\Interviews\InterviewerRoster;
use Vakanssi\Modules\Interviews\InterviewService;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\SampleJobs;
use Vakanssi\Modules\Pipeline\ApplicationService;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Security\Capabilities;
use Vakanssi\Security\ProtectedStorage;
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
 * The applications carry what a worked candidate has, so the drawer's tabs are
 * not empty ({@see seed_history()}): a CV in protected storage, ratings, team
 * notes, one upcoming interview, the email log and the stage history. The same
 * rule holds for each of them: nothing is mailed and no `vakanssi/*` action
 * fires, so no calendar invite or notification leaves the site.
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
	 * Option (vakanssi_ prefixed via helpers) recording sample candidate ids
	 * (`candidates`) and the activity rows the seed wrote (`activity`,
	 * application id => row ids).
	 */
	const OPTION = 'sample_content';

	/**
	 * Key set to true in the `changes` of every activity row the seed writes.
	 * Removal deletes only recorded rows that carry it, so a recorded id that
	 * has come to name a real row (the tables emptied and their ids reused)
	 * is never deleted. Readers of `changes` ignore keys they do not know.
	 */
	const ACTIVITY_MARK = 'sample_content';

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
		$seeded          = array();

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

			$slot       = $slots[ $definition['stage'] ];
			$created_ts = time() - ( $definition['days_ago'] * DAY_IN_SECONDS );
			$created    = gmdate( 'Y-m-d H:i:s', $created_ts );
			$job_id     = $job_ids[ $definition['job'] ];

			$application_id = (int) $applications->insert(
				array(
					'job_id'          => $job_id,
					'job_title'       => get_the_title( $job_id ),
					'candidate_id'    => $candidate_id,
					'stage_id'        => $slot['id'],
					'status'          => $stage_service->status_for_type( $slot['type'] ),
					'source'          => $definition['source'],
					'rating'          => $definition['rating'],
					'payload'         => wp_json_encode( array( 'sample' => true ) ),
					'consent_given'   => 1,
					'consent_basis'   => 'consent',
					'consent_at'      => $created,
					'retention_until' => gmdate( 'Y-m-d H:i:s', time() + ( 24 * MONTH_IN_SECONDS ) ),
					'created_at'      => $created,
				)
			);

			if ( $application_id <= 0 ) {
				// The insert failed. Nothing may hang off application 0: a CV,
				// notes or history written there would be reachable by no
				// removal. The candidate is recorded, and removal deletes it as
				// a candidate with no application.
				continue;
			}

			$meta_repo->add( $application_id, self::APP_FLAG, '1' );
			if ( '' !== $definition['cover_letter'] ) {
				$meta_repo->add( $application_id, 'cover_letter', $definition['cover_letter'] );
			}

			$application_ids[] = $application_id;
			$seeded[]          = array(
				'definition'     => $definition,
				'application_id' => $application_id,
				'candidate_id'   => $candidate_id,
				'job_id'         => $job_id,
				'created'        => $created_ts,
			);
		}

		// Merge, never rebuild: an option written by an older seed may carry
		// removal-bookkeeping keys that removal still needs, so preserve whatever
		// is already here rather than overwriting it. The candidates are
		// recorded before the history is written (file copies and all), so a
		// seed cut short there still leaves them where removal looks.
		$option = (array) vakanssi_option( self::OPTION, array() );
		vakanssi_update_option(
			self::OPTION,
			array_merge(
				$option,
				array(
					// Added to, never replaced: candidates an earlier seed
					// recorded may still be on the site (their applications
					// deleted by hand), and this seed reuses them unrecorded.
					'candidates' => array_values( array_unique( array_merge( isset( $option['candidates'] ) ? array_map( 'intval', (array) $option['candidates'] ) : array(), $recorded_ids ) ) ),
					'seeded_at'  => current_time( 'mysql', true ),
				)
			)
		);

		$this->seed_history( $seeded, $slots, $stage_service );

		return array(
			'jobs'         => $job_ids,
			'candidates'   => $candidate_ids,
			'applications' => $application_ids,
		);
	}

	/**
	 * Give the seeded applications the history a worked candidate has, so the
	 * drawer's tabs show the product instead of empty states: the CV, team
	 * notes, the upcoming interview, the emails and the moves through the
	 * pipeline. Ratings are set on the application rows themselves.
	 *
	 * Every write goes through a repository, never a service that sends or
	 * announces: no wp_mail(), no calendar invite, no `vakanssi/*` action, so
	 * nothing is announced and nothing leaves the site.
	 * Each part whose module is switched off is skipped, and so are notes and
	 * the interview when there is nobody to attribute them to.
	 *
	 * Times are UTC and follow each application's age: received, moved along
	 * at even intervals since, notes in between, nothing in the future except
	 * the interview itself.
	 *
	 * @param array<int, array<string, mixed>> $seeded        One entry per application: definition, application_id, candidate_id, job_id, created (Unix time).
	 * @param array<string, array>             $slots         Stage slots from stage_slots().
	 * @param StageService                     $stage_service Stage service.
	 * @return array<int, int[]> Application id => ids of the activity rows written on it. Each
	 *                           row is also recorded in {@see OPTION} as soon as it is written,
	 *                           so a seed cut short leaves none unrecorded.
	 */
	private function seed_history( array $seeded, array $slots, StageService $stage_service ) {
		$now       = time();
		$actor     = $this->acting_user_id();
		$activity  = new ActivityRepository();
		$notes     = vakanssi_module_active( 'notes' ) && $actor > 0 ? new NoteRepository() : null;
		$mail      = Mailer::sending_enabled() ? new Notifications() : null;
		$templates = new EmailTemplates();
		$written   = array();

		foreach ( $seeded as $app ) {
			$definition     = $app['definition'];
			$application_id = (int) $app['application_id'];
			$created        = (int) $app['created'];

			$written[ $application_id ]   = array();
			$written[ $application_id ][] = (int) $activity->insert(
				array(
					'entity_type' => 'application',
					'entity_id'   => $application_id,
					'user_id'     => 0,
					'action'      => 'application_created',
					'changes'     => wp_json_encode(
						array(
							'job_id'            => (int) $app['job_id'],
							self::ACTIVITY_MARK => true,
						)
					),
					'ip_address'  => '',
					'created_at'  => gmdate( 'Y-m-d H:i:s', $created ),
				)
			);
			$this->record_activity( $application_id, $written[ $application_id ] );

			if ( ! empty( $definition['cv'] ) ) {
				$this->attach_sample_cv( $application_id, (int) $app['candidate_id'], $definition, $created );
			}

			// The confirmation goes out as the application lands, when the
			// template is on (a site that turned it off would not have sent it).
			if ( $mail && $templates->is_enabled( 'confirmation' ) ) {
				$mail->log_sample_send( 'confirmation', $application_id, gmdate( 'Y-m-d H:i:s', $created + MINUTE_IN_SECONDS ) );
			}

			$moves = $this->seed_moves( $app, $slots, $stage_service, $actor, $now, $written[ $application_id ] );

			// A rejection follows the move when the template is on; the offer is
			// off by default, so it reads as the recruiter's "Send email & move".
			if ( $mail && isset( $moves['rejected'] ) && $templates->is_enabled( 'reject' ) ) {
				$mail->log_sample_send( 'reject', $application_id, gmdate( 'Y-m-d H:i:s', $moves['rejected'] + MINUTE_IN_SECONDS ), (int) $slots['rejected']['id'] );
			}
			if ( $mail && isset( $moves['hired'] ) ) {
				$mail->log_sample_send( 'offer', $application_id, gmdate( 'Y-m-d H:i:s', $moves['hired'] + MINUTE_IN_SECONDS ), (int) $slots['hired']['id'] );
			}

			if ( $notes ) {
				foreach ( $definition['notes'] as $note ) {
					// A share of the application's age, never later than half an
					// hour ago.
					$at = min( $now - 30 * MINUTE_IN_SECONDS, $created + (int) ( $note[0] * ( $now - $created ) ) );
					$notes->insert(
						array(
							'application_id' => $application_id,
							'user_id'        => $actor,
							'body'           => $note[1],
							'mentions'       => '[]',
							'created_at'     => gmdate( 'Y-m-d H:i:s', $at ),
						)
					);
				}
			}

			if ( ! empty( $definition['interview'] ) && isset( $moves['interview'] ) && $actor > 0 && vakanssi_module_active( 'interviews' ) ) {
				$this->seed_interview( $app, $slots['interview'], $actor, $moves['interview'], $now );
			}
		}

		return array_filter( array_map( 'array_filter', $written ) );
	}

	/**
	 * Walk one application from the entry stage to where it sits, writing the
	 * `stage_changed` audit row each move leaves (the drawer's Activity tab).
	 *
	 * On a pipeline with fewer stages a missing slot points at the entry
	 * stage, so the walk skips a stage already passed and stops at the one the
	 * application is in: never a move backwards, never one past it.
	 *
	 * @param array<string, mixed> $app           Seeded application entry.
	 * @param array<string, array> $slots         Stage slots.
	 * @param StageService         $stage_service Stage service.
	 * @param int                  $actor         User credited with the moves.
	 * @param int                  $now           Unix time of the seed.
	 * @param int[]                $written       Activity ids written on this application (appended to).
	 * @return array<string, int> Slot name => Unix time of the move into it.
	 */
	private function seed_moves( array $app, array $slots, StageService $stage_service, $actor, $now, array &$written ) {
		$paths = array(
			'new'       => array(),
			'in_review' => array( 'in_review' ),
			'interview' => array( 'in_review', 'interview' ),
			'offer'     => array( 'in_review', 'interview', 'offer' ),
			'hired'     => array( 'in_review', 'interview', 'offer', 'hired' ),
			'rejected'  => array( 'in_review', 'rejected' ),
		);

		$stage_key      = (string) $app['definition']['stage'];
		$application_id = (int) $app['application_id'];
		$created        = (int) $app['created'];
		$from           = (int) $slots['new']['id'];
		$target         = (int) $slots[ $stage_key ]['id'];
		$steps          = $target === $from ? array() : $paths[ $stage_key ];
		$count          = count( $steps );
		$last           = $created;
		$visited        = array( $from => true );
		$moves          = array();
		$activity       = new ActivityRepository();

		foreach ( $steps as $i => $step ) {
			$to = (int) $slots[ $step ]['id'];
			if ( isset( $visited[ $to ] ) ) {
				continue;
			}
			$visited[ $to ] = true;

			// Evenly spaced across the application's age, at least an hour
			// apart, and never later than an hour ago.
			$at   = min( $now - HOUR_IN_SECONDS, max( $last + HOUR_IN_SECONDS, $created + (int) ( ( $i + 1 ) * ( $now - $created ) / ( $count + 1 ) ) ) );
			$last = $at;
			$when = gmdate( 'Y-m-d H:i:s', $at );

			$status    = $stage_service->status_for_type( $slots[ $step ]['type'] );
			$written[] = (int) $activity->insert(
				array(
					'entity_type' => 'application',
					'entity_id'   => $application_id,
					'user_id'     => (int) $actor,
					'action'      => 'stage_changed',
					'changes'     => wp_json_encode(
						array(
							'from'              => $from,
							'to'                => $to,
							'status'            => $status,
							self::ACTIVITY_MARK => true,
						)
					),
					'ip_address'  => '',
					'created_at'  => $when,
				)
			);
			$this->record_activity( $application_id, $written );

			$moves[ $step ] = $at;
			$from           = $to;
			if ( $to === $target ) {
				break;
			}
		}

		return $moves;
	}

	/**
	 * Book the sample interview: two days out at 14:00 UTC, with the seeding
	 * user as organizer and, when they are on the hiring roster, interviewer.
	 *
	 * Written through the repository in the shape InterviewService::schedule()
	 * stores, because schedule() mails the calendar invite to the candidate
	 * and the interviewers and fires `vakanssi/interview/scheduled`. A sample
	 * candidate has an @example.com address, and a real site must never mail
	 * one, so there is no send to suppress: none is attempted.
	 *
	 * @param array<string, mixed> $app      Seeded application entry.
	 * @param array<string, mixed> $slot     The Interview stage slot.
	 * @param int                  $actor    Organizer user id.
	 * @param int                  $moved_at Unix time of the move into Interview.
	 * @param int                  $now      Unix time of the seed.
	 * @return int Interview id, or 0.
	 */
	private function seed_interview( array $app, array $slot, $actor, $moved_at, $now ) {
		$definition = $app['definition'];
		$day        = $now + 2 * DAY_IN_SECONDS;
		$start      = gmmktime( 14, 0, 0, (int) gmdate( 'n', $day ), (int) gmdate( 'j', $day ), (int) gmdate( 'Y', $day ) );

		return ( new InterviewRepository() )->insert(
			array(
				'application_id'  => (int) $app['application_id'],
				'candidate_id'    => (int) $app['candidate_id'],
				'job_title'       => get_the_title( (int) $app['job_id'] ),
				'organizer_id'    => (int) $actor,
				'interviewers'    => (string) wp_json_encode( InterviewerRoster::valid_ids( array( (int) $actor ) ) ),
				'title'           => InterviewService::stored_title( $definition['interview']['title'], '' ),
				'stage_id'        => (int) $slot['id'],
				'mode'            => 'video',
				'location'        => '',
				'status'          => 'scheduled',
				'scheduled_at'    => gmdate( 'Y-m-d H:i:s', $start ),
				'duration'        => 60,
				'slots'           => null,
				'token'           => wp_generate_password( 32, false ),
				'candidate_name'  => $definition['first_name'] . ' ' . $definition['last_name'],
				'candidate_email' => $definition['email'],
				'ics_uid'         => InterviewService::new_ics_uid(),
				'sequence'        => 0,
				'notes'           => $definition['interview']['notes'],
				'created_at'      => gmdate( 'Y-m-d H:i:s', min( $now, $moved_at + 30 * MINUTE_IN_SECONDS ) ),
			)
		);
	}

	/**
	 * Store a generated one-page PDF as the application's CV, through the
	 * same verified copy into protected storage that imported CVs take
	 * ({@see AbstractSource::copy_verified_into_storage()}: extension and
	 * size checks, the PDF signature check, a random file name, 0600). It is
	 * then served like any CV, by the authenticated download endpoint, and
	 * deleted with the application.
	 *
	 * The PDF is written to the system temp folder for that copy and deleted
	 * straight after. When storage cannot take it, the application simply has
	 * no CV.
	 *
	 * @param int                  $application_id Application id.
	 * @param int                  $candidate_id   Candidate id.
	 * @param array<string, mixed> $definition     Candidate definition.
	 * @param int                  $created        Unix time the application arrived.
	 * @return int File row id, or 0.
	 */
	private function attach_sample_cv( $application_id, $candidate_id, array $definition, $created ) {
		$storage = new ProtectedStorage();
		$tmp     = trailingslashit( get_temp_dir() ) . 'vakanssi-sample-cv-' . wp_generate_password( 12, false ) . '.pdf';
		$pdf     = self::sample_cv_pdf( $definition['first_name'] . ' ' . $definition['last_name'], $definition['cv']['headline'], $definition['cv']['lines'] );

		if ( false === file_put_contents( $tmp, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a generated sample CV written to the system temp folder for the verified copy below and deleted right after; WP_Filesystem may need FTP credentials, which the Playground and the setup wizard cannot supply.
			return 0;
		}
		$stored = AbstractSource::copy_verified_into_storage( $storage, $tmp );
		wp_delete_file( $tmp );
		if ( null === $stored ) {
			return 0;
		}

		$files   = new FileRepository();
		$file_id = (int) $files->insert(
			array(
				'application_id' => (int) $application_id,
				'candidate_id'   => (int) $candidate_id,
				'path'           => $stored['path'],
				'filename'       => ProtectedStorage::safe_filename( $definition['first_name'] . '-' . $definition['last_name'] . '-CV.pdf' ),
				'mime'           => $stored['mime'],
				'size'           => $stored['size'],
				'hash'           => $stored['hash'],
				'created_at'     => gmdate( 'Y-m-d H:i:s', (int) $created ),
			)
		);
		if ( ! $file_id ) {
			// A row that did not land must not leave its bytes behind.
			$storage->delete_stored( $stored['path'] );
		}

		return $file_id;
	}

	/**
	 * A minimal one-page PDF: the name, a headline, three lines and a footer
	 * saying it is sample data. Standard Helvetica, so nothing is embedded;
	 * the cross-reference offsets are computed, so viewers open it without a
	 * repair pass. Text is ASCII by construction (the definitions below).
	 *
	 * @param string   $name     Candidate name.
	 * @param string   $headline One-line headline.
	 * @param string[] $lines    Body lines.
	 * @return string PDF bytes.
	 */
	public static function sample_cv_pdf( $name, $headline, array $lines ) {
		$text = static function ( $value ) {
			$value = (string) preg_replace( '/[^\x20-\x7E]/', '', (string) $value );

			return '(' . strtr(
				$value,
				array(
					'\\' => '\\\\',
					'('  => '\\(',
					')'  => '\\)',
				)
			) . ')';
		};

		$stream  = 'BT /F1 22 Tf 56 770 Td ' . $text( $name ) . " Tj ET\n";
		$stream .= 'BT /F2 13 Tf 56 744 Td ' . $text( $headline ) . " Tj ET\n";
		$stream .= "BT /F2 11 Tf 16 TL 56 708 Td\n";
		foreach ( array_values( $lines ) as $i => $line ) {
			$stream .= ( $i > 0 ? 'T* ' : '' ) . $text( $line ) . " Tj\n";
		}
		$stream .= "ET\n";
		$stream .= 'BT /F2 9 Tf 56 56 Td ' . $text( 'Sample CV created by Vakanssi to show how CVs look. Not a real person.' ) . " Tj ET\n";

		$objects = array(
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>',
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
			'<< /Length ' . strlen( $stream ) . " >>\nstream\n" . $stream . 'endstream',
		);

		$pdf     = "%PDF-1.4\n";
		$offsets = array();
		foreach ( $objects as $i => $object ) {
			$offsets[] = strlen( $pdf );
			$pdf      .= ( $i + 1 ) . " 0 obj\n" . $object . "\nendobj\n";
		}

		$xref = strlen( $pdf );
		$pdf .= 'xref' . "\n0 " . ( count( $objects ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $offsets as $offset ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offset );
		}
		$pdf .= 'trailer' . "\n<< /Size " . ( count( $objects ) + 1 ) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";

		return $pdf;
	}

	/**
	 * Record the activity rows written on one sample application, for removal.
	 * Added to what is recorded, never replacing it: ids from an earlier seed
	 * whose applications someone deleted by hand are still waiting there.
	 *
	 * @param int   $application_id Application id.
	 * @param int[] $row_ids        Activity row ids.
	 * @return void
	 */
	private function record_activity( $application_id, array $row_ids ) {
		$row_ids = array_values( array_filter( array_map( 'intval', $row_ids ) ) );
		if ( array() === $row_ids ) {
			return;
		}

		$option   = (array) vakanssi_option( self::OPTION, array() );
		$recorded = isset( $option['activity'] ) && is_array( $option['activity'] ) ? $option['activity'] : array();

		$recorded[ (int) $application_id ] = $row_ids;
		$option['activity']                = $recorded;
		vakanssi_update_option( self::OPTION, $option );
	}

	/**
	 * Who the sample notes, moves and interview are credited to: the user
	 * running the seed when they can see applications, otherwise the first
	 * administrator (the Playground blueprint seeds from a script with no
	 * user, and bin/seed-demo-data.php credits the same person), otherwise
	 * nobody (0), and those parts are skipped.
	 *
	 * @return int
	 */
	private function acting_user_id() {
		$user_id = get_current_user_id();
		if ( $user_id > 0 && user_can( $user_id, Capabilities::VIEW_APPLICATIONS ) ) {
			return (int) $user_id;
		}

		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'fields'  => 'ID',
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);

		return $admins ? (int) $admins[0] : 0;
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

		$option = (array) vakanssi_option( self::OPTION, array() );

		// 1. Applications first. ApplicationService::delete() is the full GDPR
		// cascade, which covers everything the seed hangs off an application:
		// the CV (bytes first, then the row), meta, notes, the email log,
		// interviews and evaluations (PersonalDataCategories), the rating (a
		// column of the row itself) and, through StageEventLogger's
		// `vakanssi/application/deleted` listener, the stage events.
		$service      = new ApplicationService();
		$applications = new ApplicationRepository();
		$failed       = array();
		foreach ( ( new ApplicationMetaRepository() )->application_ids_with( self::APP_FLAG ) as $application_id ) {
			if ( true === $service->delete( $application_id ) ) {
				++$counts['applications'];
			} else {
				$failed[] = (int) $application_id;
			}
		}

		// The one thing that cascade keeps on purpose is the audit trail. The
		// rows the seed wrote there record nothing anyone did, so they go: the
		// ids recorded at seed time, per application. Only a sample application
		// this removal could not delete keeps its history, recorded for the
		// retry. Every other one goes, whether its application is gone (deleted
		// now, or by hand before) or still there without its sample flag (the
		// retention purge anonymises in place and clears the flag): kept, those
		// ids would sit in the option for good, since no removal reaches them.
		$history = array();
		foreach ( isset( $option['activity'] ) ? (array) $option['activity'] : array() as $application_id => $row_ids ) {
			$application_id = (int) $application_id;
			if ( $application_id <= 0 || ! is_array( $row_ids ) ) {
				continue;
			}
			// Also kept when the delete itself failed, so a retry can find them.
			if ( in_array( $application_id, $failed, true )
				|| false === ( new ActivityRepository() )->delete_ids_for_entities( $row_ids, 'application', array( $application_id ), '"' . self::ACTIVITY_MARK . '":true' ) ) {
				$history[ $application_id ] = array_map( 'intval', $row_ids );
			}
		}

		// 2. Candidates recorded at seed time — and only those with zero
		// remaining applications, so a candidate who later applied for a real
		// job is kept.
		$candidates = new CandidateRepository();
		$ids        = isset( $option['candidates'] ) ? array_map( 'intval', (array) $option['candidates'] ) : array();
		$left       = array();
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
				$left[] = $candidate_id;
			} elseif ( $tx->commit() ) {
				++$counts['candidates'];
			} else {
				$left[] = $candidate_id;
			}
		}

		// 3. Flagged jobs, re-checked defensively before deletion. The sample
		// applications are gone by now, so any application still pointing at
		// a job is real: keep that job, as a draft, and unflag it.
		//
		// Except a job still holding a sample application this removal could
		// not delete: that application is not real, so the job stays a sample
		// job, flagged and hidden, for the retry to finish. Counted as real, it
		// was turned into an ordinary draft the retry could no longer find,
		// and the user was told real people had applied to it.
		$waiting = array();
		foreach ( $failed as $application_id ) {
			$row = $applications->find( $application_id );
			if ( $row ) {
				$waiting[ (int) $row['job_id'] ] = true;
			}
		}
		foreach ( $this->sample_job_ids() as $job_id ) {
			$post = get_post( $job_id );
			if ( ! $post instanceof \WP_Post || JobPostType::POST_TYPE !== $post->post_type ) {
				continue;
			}
			if ( '1' !== get_post_meta( $job_id, self::JOB_FLAG, true ) || isset( $waiting[ (int) $job_id ] ) ) {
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

		if ( array() !== $failed || array() !== $history ) {
			// A sample application could not be deleted (most often a CV whose
			// bytes could not be removed), or its recorded history could not,
			// so the removal is not finished. Keep what a retry needs to finish
			// it: the candidates not removed yet and the history ids. Forgotten
			// here, a retry would leave those candidates and rows behind for good.
			vakanssi_update_option(
				self::OPTION,
				array(
					'candidates' => $left,
					'activity'   => $history,
				)
			);
		} else {
			vakanssi_update_option( self::OPTION, false );
			delete_option( 'vakanssi_' . self::OPTION );
		}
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
	 * this is throwaway demo data. So do the notes, CV lines and interview
	 * details: they stand for what a team and a candidate wrote, which is in
	 * their own language, not the site's.
	 *
	 * Each entry also carries its depth: `rating` (0 to 4, 0 is unrated),
	 * `notes` (share of the application's age at which each was written, and
	 * its text), `cv` (headline and three lines of a generated PDF, or empty)
	 * and `interview` (title and staff notes of an upcoming interview, or
	 * empty). Reviewed candidates (In Review and later) are rated.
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
				'rating'       => 0,
				'notes'        => array(),
				'cv'           => array(),
				'interview'    => array(),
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
				'rating'       => 0,
				'notes'        => array(),
				'cv'           => array(),
				'interview'    => array(),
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
				'rating'       => 3,
				'notes'        => array(
					array( 0.6, 'Strong portfolio. The design system case study is exactly the work this role needs.' ),
					array( 0.85, 'Referred by Ana on the platform team. Worth a first call this week.' ),
				),
				'cv'           => array(
					'headline' => 'Senior product designer',
					'lines'    => array(
						'Eight years designing B2B SaaS products, the last four leading a design system.',
						'Runs discovery, prototyping and usability testing end to end.',
						'Based in London. Portfolio and references on request.',
					),
				),
				'interview'    => array(),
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
				'rating'       => 3,
				'notes'        => array(
					array( 0.6, 'Phone screen went well: clear on API design and testing. Moving him to a technical interview.' ),
					array( 0.8, 'Ask about his on-call experience in the technical round.' ),
				),
				'cv'           => array(
					'headline' => 'Backend engineer',
					'lines'    => array(
						'Six years building APIs and data pipelines in PHP and Go.',
						'Owns code review and testing practice on a team of five.',
						'Remote from Manchester, UK.',
					),
				),
				'interview'    => array(
					'title' => 'Technical interview',
					'notes' => 'Focus on API design and how he tests his code.',
				),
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
				'rating'       => 4,
				'notes'        => array(
					array( 0.55, 'Excellent technical interview. Strongest backend candidate so far.' ),
					array( 0.8, 'Offer drafted at the top of the range. Waiting on her reply.' ),
				),
				'cv'           => array(
					'headline' => 'Senior backend engineer',
					'lines'    => array(
						'Eight years of PHP and Go. Maintains a queue system that runs forty million jobs a day.',
						'Led the move from a monolith to services with no downtime.',
						'Remote from Toronto, Canada.',
					),
				),
				'interview'    => array(),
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
				'rating'       => 4,
				'notes'        => array(
					array( 0.5, 'Great with customers in the role play, and happy with the part-time schedule.' ),
					array( 0.85, 'Accepted the offer. Start date confirmed for the first of next month.' ),
				),
				'cv'           => array(
					'headline' => 'Customer support specialist',
					'lines'    => array(
						'Three years in customer support for a software company.',
						'Writes help-center articles and triages bugs with engineering.',
						'Lives in Austin and is free for part-time shifts.',
					),
				),
				'interview'    => array(),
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
				'rating'       => 2,
				'notes'        => array(
					array( 0.6, 'Friendly and clear, but looking for full-time hours, and this role is part time.' ),
				),
				'cv'           => array(),
				'interview'    => array(),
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
