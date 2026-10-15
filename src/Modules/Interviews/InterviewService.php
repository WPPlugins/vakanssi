<?php
/**
 * Recruiter-driven interview scheduling orchestration.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Interviews;

use Vakanssi\Audit\AuditLogger;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\InterviewRepository;
use Vakanssi\Modules\Email\EmailTemplates;
use Vakanssi\Modules\Email\Mailer;
use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates, cancels, and reschedules fixed-time interviews and sends calendar
 * invites.
 *
 * Invites are delivered as the `text/calendar; method=REQUEST` part of an email
 * (via PHPMailer's `Ical`, injected on a scoped `phpmailer_init` hook), so Google,
 * Outlook, and Apple render an actionable event — no OAuth required. A stable
 * `ics_uid` plus an increasing `sequence` means cancellations update the same
 * calendar entry. This is the calendar-agnostic core; live two-way OAuth sync
 * layers on top later behind a provider seam without changing this class.
 * Other callers reuse the invite path through {@see send_scheduled_invite()}.
 */
final class InterviewService {

	/**
	 * @var InterviewRepository
	 */
	private $repo;

	/**
	 * @var AuditLogger
	 */
	private $audit;

	/**
	 * Delivery summary (sent/failed counts) from the most recent send_invites()
	 * call on this instance. Observability only (Q2) — not a retry mechanism;
	 * failures are already logged per-recipient to `vakanssi_emails`.
	 *
	 * @var array{sent:int, failed:int}
	 */
	private $last_invite_result = array(
		'sent'   => 0,
		'failed' => 0,
	);

	/**
	 * Constructor.
	 *
	 * @param InterviewRepository|null $repo  Interview repository.
	 * @param AuditLogger|null         $audit Audit logger.
	 */
	public function __construct( ?InterviewRepository $repo = null, ?AuditLogger $audit = null ) {
		$this->repo  = $repo ? $repo : new InterviewRepository();
		$this->audit = $audit ? $audit : new AuditLogger();
	}

	/**
	 * Schedule a fixed-time interview and send calendar invites.
	 *
	 * Requires a start time.
	 *
	 * Idempotent against a doubled create (a double-submit, or a client
	 * retrying a request whose response it never saw): the whole
	 * duplicate-check-then-insert sequence runs under a MySQL named lock
	 * scoped to the application, so two nearly-simultaneous calls serialize
	 * rather than race. The second one to acquire the lock finds the first's
	 * just-inserted row via {@see InterviewRepository::find_recent_duplicate()}
	 * and returns its id — no second row, no second calendar invite.
	 *
	 * @param array<string, mixed> $input        Sanitised interview fields.
	 * @param int                  $organizer_id Acting user id.
	 * @return int|\WP_Error New (or the existing duplicate's) interview id, or an error.
	 */
	public function schedule( array $input, $organizer_id ) {
		$application_id = (int) ( $input['application_id'] ?? 0 );
		if ( $application_id <= 0 ) {
			return new \WP_Error( 'vakanssi_invalid', __( 'Missing application.', 'vakanssi' ) );
		}

		$start = (int) ( $input['start'] ?? 0 );
		if ( $start <= 0 ) {
			return new \WP_Error( 'vakanssi_interview_no_time', __( 'An interview needs a start time.', 'vakanssi' ) );
		}

		$interviewer = array_values( array_unique( array_map( 'intval', (array) ( $input['interviewers'] ?? array() ) ) ) );
		$rejected    = $this->rejected_interviewer_error( $interviewer );
		if ( $rejected ) {
			return $rejected;
		}

		$too_long = InterviewSettings::duration_error( $input['duration'] ?? 0 );
		if ( $too_long ) {
			return $too_long;
		}

		$scheduled_at = gmdate( 'Y-m-d H:i:s', $start );

		global $wpdb;
		$lock = vakanssi_lock_name( 'int_sched_' . $application_id );
		// Blocking (3s) rather than fail-fast: the second caller WAITS for the
		// first to finish its insert + invite, then the duplicate check below
		// finds that row and piggybacks on it, instead of being told to retry.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- MySQL named lock (GET_LOCK) so two requests cannot schedule an interview for the same application at once; no WordPress API takes a named lock, and a lock result is never cached.
			return new \WP_Error( 'vakanssi_conflict', __( 'Another interview is being scheduled for this application right now. Try again in a moment.', 'vakanssi' ), array( 'status' => 409 ) );
		}

		try {
			$duplicate = $this->repo->find_recent_duplicate( $application_id, $scheduled_at );
			if ( $duplicate ) {
				return (int) $duplicate['id'];
			}

			$duration = max( InterviewSettings::MIN_DURATION, (int) ( $input['duration'] ?? 45 ) );
			$token    = wp_generate_password( 32, false );
			$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$ics_uid  = 'vakanssi-' . $token . '@' . ( $host ? $host : 'vakanssi' );

			$row = array(
				'application_id'  => $application_id,
				'candidate_id'    => (int) ( $input['candidate_id'] ?? 0 ),
				'job_title'       => (string) ( $input['job_title'] ?? '' ),
				'organizer_id'    => (int) $organizer_id,
				'interviewers'    => (string) wp_json_encode( $interviewer ),
				// `??` is not enough: the REST controller always SETS `title`, to ''
				// when the field was left blank, so the key exists and the default
				// never fired — leaving the invite with no name of its own.
				'title'           => '' !== trim( (string) ( $input['title'] ?? '' ) )
					? (string) $input['title']
					: __( 'Interview', 'vakanssi' ),
				'stage_id'        => (int) ( $input['stage_id'] ?? 0 ),
				'mode'            => $this->clean_mode( $input['mode'] ?? 'video' ),
				'location'        => (string) ( $input['location'] ?? '' ),
				'duration'        => $duration,
				'token'           => $token,
				'candidate_name'  => (string) ( $input['candidate_name'] ?? '' ),
				'candidate_email' => (string) ( $input['candidate_email'] ?? '' ),
				'ics_uid'         => $ics_uid,
				'sequence'        => 0,
				'notes'           => (string) ( $input['notes'] ?? '' ),
				'status'          => 'scheduled',
				'scheduled_at'    => $scheduled_at,
				'slots'           => null,
			);

			$id = $this->repo->insert( $row );
			if ( $id <= 0 ) {
				return new \WP_Error( 'vakanssi_db', __( 'Could not save the interview.', 'vakanssi' ) );
			}

			$row['id'] = $id;

			$this->send_invites( $row, 'REQUEST' );

			$this->audit->log( 'interview', $id, 'interview_scheduled', array( 'application_id' => $application_id ) );

			/**
			 * Fires after an interview is created.
			 *
			 * @param int   $interview_id Interview id.
			 * @param array $interview    Stored interview row.
			 */
			do_action( 'vakanssi/interview/scheduled', $id, $row );

			return $id;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the MySQL named lock taken above with GET_LOCK; no WordPress API releases a named lock.
		}
	}

	/**
	 * Cancel an interview and notify the people who were told about it: a
	 * calendar CANCEL to every attendee for a row that had a time.
	 *
	 * A compare-and-swap UPDATE ({@see InterviewRepository::cancel_if_not_canceled()})
	 * performs the actual transition, keyed on the row not already being
	 * `canceled`, so two nearly-simultaneous cancels (a doubled click, a
	 * retried request) cannot both send the CANCEL calendar message or both
	 * bump SEQUENCE — only the request that wins the race does; the other is
	 * a silent, side-effect-free no-op. Cancel is idempotent to the caller
	 * either way (both return without an error), unless an `$expected_status`
	 * precondition is given and doesn't match.
	 *
	 * @param int         $interview_id    Interview id.
	 * @param string|null $expected_status Optional precondition: the status the
	 *                                     caller last saw this interview in. A
	 *                                     live mismatch is reported as a
	 *                                     `vakanssi_conflict` (409) BEFORE the
	 *                                     CAS is attempted. Absent (the default,
	 *                                     or an empty string) means no
	 *                                     precondition — legacy behaviour.
	 * @return bool|\WP_Error True if this call performed the cancellation, false
	 *                        if the interview didn't exist or was already
	 *                        canceled (idempotent no-op), or a WP_Error if
	 *                        `$expected_status` doesn't match the live row.
	 */
	public function cancel( $interview_id, $expected_status = null ) {
		$interview_id = (int) $interview_id;
		$interview    = $this->repo->find( $interview_id );
		if ( ! $interview ) {
			return false;
		}

		// Cheap early exit only. The precondition is ENFORCED inside the
		// conditional UPDATE below, because this read-then-compare let two
		// requests both pass before either wrote: a cancel and a complete
		// racing on one interview both saw `scheduled`, both proceeded, and the
		// cancel then overwrote the completion and emailed the candidate a
		// cancellation for an interview a colleague had just marked as done.
		$conflict = $this->check_expected_status( $interview, $expected_status );
		if ( $conflict ) {
			return $conflict;
		}

		if ( 'canceled' === (string) $interview['status'] ) {
			return false;
		}

		if ( 1 !== $this->repo->cancel_if_not_canceled( $interview_id, $expected_status ) ) {
			// Nothing transitioned. Either another request canceled it first —
			// an idempotent no-op with no duplicate side effects — or the row
			// moved to a state this caller never agreed to (it was completed or
			// rescheduled under us), which the caller must be told about rather
			// than have silently applied.
			$fresh = $this->repo->find( $interview_id );

			if ( $fresh && 'canceled' !== (string) $fresh['status'] ) {
				return new \WP_Error(
					'vakanssi_conflict',
					__( 'Someone else already changed this interview. Refresh to see its current state.', 'vakanssi' ),
					array( 'status' => 409 )
				);
			}

			return false;
		}

		// Re-find the fresh row so the CANCEL calendar message carries the
		// accurate, just-bumped SEQUENCE — never the stale in-memory copy.
		$interview = $this->repo->find( $interview_id );

		// A row with a `scheduled_at` has attendees holding a calendar entry,
		// which a CANCEL withdraws. A row without one has no entry anywhere, so
		// there is no calendar message to send.
		if ( ! empty( $interview['scheduled_at'] ) ) {
			$this->send_invites( $interview, 'CANCEL' );
		} else {
			$this->last_invite_result = array(
				'sent'   => 0,
				'failed' => 0,
			);
		}

		$this->audit->log( 'interview', $interview_id, 'interview_canceled', array() );

		/**
		 * Fires after an interview is cancelled.
		 *
		 * @param int   $interview_id Interview id.
		 * @param array $interview    Stored interview row.
		 */
		do_action( 'vakanssi/interview/canceled', $interview_id, $interview );

		return true;
	}

	/**
	 * Mark a scheduled interview as completed. Only a currently `scheduled`
	 * interview transitions — any other one is
	 * rejected as a `vakanssi_conflict` (409). No calendar message is sent:
	 * completion is an internal state change, not something the candidate is
	 * notified about.
	 *
	 * The transition is a compare-and-swap UPDATE
	 * ({@see InterviewRepository::complete_scheduled()}) keyed on the row
	 * still being `scheduled`, so a request racing a concurrent cancel/reschedule
	 * for the same interview cannot complete a row that just changed under it.
	 *
	 * @param int         $interview_id    Interview id.
	 * @param string|null $expected_status Optional precondition, checked BEFORE
	 *                                     the CAS — see {@see cancel()}.
	 * @return true|\WP_Error
	 */
	public function complete( $interview_id, $expected_status = null ) {
		$interview_id = (int) $interview_id;
		$interview    = $this->repo->find( $interview_id );
		if ( ! $interview ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Interview not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$conflict = $this->check_expected_status( $interview, $expected_status );
		if ( $conflict ) {
			return $conflict;
		}

		if ( 1 !== $this->repo->complete_scheduled( $interview_id ) ) {
			return new \WP_Error( 'vakanssi_conflict', __( 'This interview is no longer in a scheduled state.', 'vakanssi' ), array( 'status' => 409 ) );
		}

		$interview['status'] = 'completed';
		$this->audit->log( 'interview', $interview_id, 'interview_completed', array() );

		/**
		 * Fires after an interview is marked completed.
		 *
		 * @param int                  $interview_id Interview id.
		 * @param array<string, mixed> $interview    Stored interview row.
		 */
		do_action( 'vakanssi/interview/completed', $interview_id, $interview );

		return true;
	}

	/**
	 * Reschedule a scheduled interview to a new time: bumps the RFC 5545 SEQUENCE
	 * and re-sends calendar invites so attendees' clients update the same event.
	 * Only a currently `scheduled` interview can be rescheduled — any other one
	 * is rejected as a `vakanssi_conflict` (409).
	 *
	 * The transition is a compare-and-swap UPDATE
	 * ({@see InterviewRepository::reschedule_scheduled()}) keyed on the row
	 * still being `scheduled`, with the SEQUENCE bump happening in the same
	 * SQL statement — never a PHP-side read-then-`+1` — so two racing
	 * reschedules (or a reschedule racing a cancel) cannot lose a bump or
	 * apply on top of a row that changed underneath them.
	 *
	 * @param int         $interview_id    Interview id.
	 * @param int         $start           New start time (Unix timestamp).
	 * @param string|null $expected_status Optional precondition, checked BEFORE
	 *                                     the CAS — see {@see cancel()}.
	 * @return true|\WP_Error
	 */
	public function reschedule( $interview_id, $start, $expected_status = null ) {
		if ( (int) $start <= 0 ) {
			return new \WP_Error( 'vakanssi_invalid_time', __( 'Choose a valid date and time.', 'vakanssi' ) );
		}

		$interview_id = (int) $interview_id;
		$interview    = $this->repo->find( $interview_id );
		if ( ! $interview ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Interview not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$conflict = $this->check_expected_status( $interview, $expected_status );
		if ( $conflict ) {
			return $conflict;
		}

		$old_datetime = (string) ( $interview['scheduled_at'] ?? '' );
		$new_datetime = gmdate( 'Y-m-d H:i:s', (int) $start );

		if ( 1 !== $this->repo->reschedule_scheduled( $interview_id, $new_datetime ) ) {
			return new \WP_Error( 'vakanssi_conflict', __( 'This interview is no longer in a scheduled state, so it cannot be rescheduled.', 'vakanssi' ), array( 'status' => 409 ) );
		}

		$updated = $this->repo->find( $interview_id );

		$this->send_invites( $updated, 'REQUEST' );
		$this->audit->log( 'interview', $interview_id, 'interview_rescheduled', array( 'start' => (int) $start ) );

		/**
		 * Fires after a scheduled interview's time is changed.
		 *
		 * @since 0.32.0
		 *
		 * @param int    $interview_id Interview id.
		 * @param string $old_datetime Previous `scheduled_at` (GMT mysql datetime),
		 *                             '' if the interview had none.
		 * @param string $new_datetime New `scheduled_at` (GMT mysql datetime).
		 */
		do_action( 'vakanssi/interview/rescheduled', $interview_id, $old_datetime, $new_datetime );

		return true;
	}

	/**
	 * Update a live interview's details (interviewers, mode, location, title,
	 * duration, notes) — everything except the time, which is Reschedule.
	 *
	 * A `scheduled` interview is editable: attendees hold a calendar entry, so
	 * the bumped SEQUENCE plus a re-sent REQUEST makes their clients update the
	 * same event in place. A canceled or completed interview is rejected as a
	 * `vakanssi_conflict` (409).
	 *
	 * The transition is a compare-and-swap UPDATE
	 * ({@see InterviewRepository::update_details_scheduled()}) keyed on the row
	 * still being in the status this call read, with the SEQUENCE bump happening
	 * in the same SQL statement — see {@see reschedule()}.
	 *
	 * @param int                  $interview_id    Interview id.
	 * @param array<string, mixed> $input           Editable fields.
	 * @param string|null          $expected_status Optional precondition, checked
	 *                                              BEFORE the CAS — see {@see cancel()}.
	 * @return true|\WP_Error
	 */
	public function update_details( $interview_id, array $input, $expected_status = null ) {
		$interview_id = (int) $interview_id;
		$interview    = $this->repo->find( $interview_id );
		if ( ! $interview ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Interview not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$conflict = $this->check_expected_status( $interview, $expected_status );
		if ( $conflict ) {
			return $conflict;
		}

		// Read once, then bound into the UPDATE below so the row cannot change
		// status between this check and the write. A row whose status is not
		// editable is refused here rather than being handed to a CAS that would
		// match nothing and report the same thing less precisely.
		$status   = (string) $interview['status'];
		$editable = array( 'scheduled' );
		if ( ! in_array( $status, $editable, true ) ) {
			return new \WP_Error( 'vakanssi_conflict', __( 'This interview is no longer in a state that can be edited.', 'vakanssi' ), array( 'status' => 409 ) );
		}

		$interviewers = array_values( array_unique( array_map( 'intval', (array) ( $input['interviewers'] ?? array() ) ) ) );
		$rejected     = $this->rejected_interviewer_error( $interviewers );
		if ( $rejected ) {
			return $rejected;
		}

		$title    = (string) ( $input['title'] ?? $interview['title'] );
		$mode     = $this->clean_mode( $input['mode'] ?? $interview['mode'] );
		$location = (string) ( $input['location'] ?? '' );
		// A length that was not sent, or that equals the stored one (the edit form
		// sends the current length on every save), keeps the stored one exactly,
		// even one above today's maximum saved before it existed: editing the
		// location must not shorten the interview or be refused. A changed length
		// is checked.
		if ( isset( $input['duration'] ) && (int) $input['duration'] !== (int) $interview['duration'] ) {
			$too_long = InterviewSettings::duration_error( $input['duration'] );
			if ( $too_long ) {
				return $too_long;
			}
			$duration = max( InterviewSettings::MIN_DURATION, (int) $input['duration'] );
		} else {
			$duration = (int) $interview['duration'];
		}
		// `??` against the stored value, not '': an edit form that does not send
		// the field at all (an older island, or an API client that only wants to
		// change the location) must not silently erase the notes. `location`
		// above defaults to '' because the form always sends it; `notes` is
		// newer, so a payload without it means "leave them alone".
		$notes = array_key_exists( 'notes', $input ) && null !== $input['notes']
			? (string) $input['notes']
			: (string) $interview['notes'];

		$affected = $this->repo->update_details_scheduled( $interview_id, $title, $mode, $location, $duration, (string) wp_json_encode( $interviewers ), $notes, $status );
		if ( 1 !== $affected ) {
			return new \WP_Error( 'vakanssi_conflict', __( 'Someone else already changed this interview. Refresh to see its current state.', 'vakanssi' ), array( 'status' => 409 ) );
		}

		$updated = $this->repo->find( $interview_id );

		// Only a scheduled interview has attendees holding a calendar entry to
		// update. Any other row has no entry anywhere: send_invites() would bail
		// on the missing scheduled_at anyway, but saying so here keeps the
		// invite-result summary honest instead of reporting a silent 0/0 send.
		if ( 'scheduled' === $status ) {
			$this->send_invites( $updated, 'REQUEST' );
		} else {
			$this->last_invite_result = array(
				'sent'   => 0,
				'failed' => 0,
			);
		}

		$this->audit->log( 'interview', $interview_id, 'interview_updated', array() );

		return true;
	}

	/**
	 * Check an optional `expected_status` precondition against the live row,
	 * BEFORE any CAS write is attempted, so a client that already knows the
	 * interview's last-seen status gets a precise conflict rather than either
	 * a silent overwrite or a generic "no longer scheduled" message.
	 *
	 * @param array<string, mixed> $interview       Freshly-read interview row.
	 * @param string|null          $expected_status Caller's last-known status, or
	 *                                              null/'' for no precondition.
	 * @return \WP_Error|null A 409 `vakanssi_conflict` on mismatch, null otherwise.
	 */
	private function check_expected_status( array $interview, $expected_status ) {
		if ( null === $expected_status || '' === $expected_status ) {
			return null;
		}

		if ( (string) $expected_status === (string) $interview['status'] ) {
			return null;
		}

		return new \WP_Error(
			'vakanssi_conflict',
			__( 'Someone else already changed this interview. Refresh to see its current state.', 'vakanssi' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * P0-3: validate a candidate `interviewers` id list against the hiring
	 * roster (administrator + the three Vakanssi hiring roles — the single
	 * source of truth for who may be an interviewer is
	 * {@see InterviewerRoster::ROLES}) BEFORE anything is persisted.
	 *
	 * Without this, any WordPress user id (e.g. a Subscriber) could be stored
	 * as an interviewer and later mailed the candidate's PII in a calendar
	 * invite ({@see attendees()} resolves the id and names the candidate as an
	 * ATTENDEE). The rejection names the offending ids (numeric only) so the
	 * caller can fix its request, without exposing any other account data.
	 *
	 * @param array<int, int> $interviewer_ids Already-cast, de-duplicated ids.
	 * @return \WP_Error|null A `vakanssi_invalid_interviewer` error, or null if all valid.
	 */
	private function rejected_interviewer_error( array $interviewer_ids ) {
		$rejected = InterviewerRoster::invalid_ids( $interviewer_ids );
		if ( empty( $rejected ) ) {
			return null;
		}

		return new \WP_Error(
			'vakanssi_invalid_interviewer',
			sprintf(
				/* translators: %s: comma-separated numeric WordPress user ids that are not on the hiring team. */
				__( 'These user ids are not on the hiring team and cannot be added as interviewers: %s', 'vakanssi' ),
				implode( ', ', $rejected )
			)
		);
	}

	/**
	 * Send calendar invites (REQUEST) for an already-persisted scheduled interview.
	 *
	 * Public seam so another flow that confirms an interview reuses the exact
	 * invite path.
	 *
	 * @param array<string, mixed> $row Interview row (with scheduled_at set).
	 * @return void
	 */
	public function send_scheduled_invite( array $row ) {
		$this->send_invites( $row, 'REQUEST' );
	}

	/**
	 * Delivery summary (sent/failed counts) from the most recent invite send on
	 * this instance (Q2) — e.g. after {@see schedule()} or {@see update_details()}.
	 * Observability only: a caller (the REST layer) can surface "some invites
	 * failed" without this becoming a retry mechanism; failures are already
	 * logged per-recipient to `vakanssi_emails`.
	 *
	 * @return array{sent:int, failed:int}
	 */
	public function last_invite_result() {
		return $this->last_invite_result;
	}

	/**
	 * Drawer payload: the interviews for an application, shaped for the JS island.
	 *
	 * @param int $application_id Application id.
	 * @return array<int, array<string, mixed>>
	 */
	public function build_payload( $application_id ) {
		$rows = $this->repo->for_application( (int) $application_id );

		/*
		 * Which of the STORED interviewer ids are still on the hiring roster,
		 * decided here rather than by whether the drawer's picker happens to
		 * show them.
		 *
		 * The picker is InterviewerRoster::all(), which caps at 100 users by
		 * display name. The edit form used to seed its checkboxes by
		 * intersecting an interview's stored ids with that capped list, so on a
		 * site with more than 100 hiring-role users, interviewer 101 had no
		 * checkbox, was dropped from the form's state, and a save that only
		 * changed the location silently removed them from the interview and
		 * from the invite. The server's own guard (valid_ids()) is uncapped and
		 * would have accepted them.
		 *
		 * This is the #247 shape: re-deriving stored state from a live-FILTERED
		 * view of it. The fix is to send the authoritative answer with the row.
		 * One extra user query per drawer open, batched across every interview.
		 */
		$stored = array();
		foreach ( $rows as $row ) {
			foreach ( (array) json_decode( (string) ( $row['interviewers'] ?? '' ), true ) as $uid ) {
				$stored[] = (int) $uid;
			}
		}
		$still_valid = array_flip( InterviewerRoster::valid_ids( $stored ) );

		return array_map(
			static function ( $row ) use ( $still_valid ) {
				$start = ! empty( $row['scheduled_at'] ) ? strtotime( $row['scheduled_at'] . ' UTC' ) : 0;

				$interviewer_ids = json_decode( (string) ( $row['interviewers'] ?? '' ), true );
				$interviewers    = array();
				$options         = array();
				foreach ( (array) $interviewer_ids as $uid ) {
					$user = get_userdata( (int) $uid );
					if ( ! $user ) {
						continue;
					}

					$interviewers[] = PlainText::from_html( $user->display_name );

					// Only the ones the roster guard would still accept: a
					// teammate whose hiring role was removed must not come back
					// as a pre-checked box the save would then reject.
					if ( isset( $still_valid[ (int) $uid ] ) ) {
						$options[] = array(
							'id'   => (int) $uid,
							'name' => PlainText::from_html( $user->display_name ),
						);
					}
				}

				// The drawer renders this JSON as text, and the edit form seeds
				// its fields from it. Title and location were stored through
				// sanitize_text_field() and notes through
				// sanitize_textarea_field(), which write a `<` as `&lt;`;
				// display names are stored entity-escaped by WordPress. All
				// are decoded once here; a save stores them the same way again.
				$item = array(
					'id'                  => (int) $row['id'],
					'title'               => PlainText::from_html( $row['title'] ),
					'mode'                => (string) $row['mode'],
					'location'            => PlainText::from_html( $row['location'] ),
					'status'              => (string) $row['status'],
					'duration'            => (int) $row['duration'],
					'updated_at'          => isset( $row['updated_at'] ) ? (string) $row['updated_at'] : null,
					'when'                => $start ? wp_date( 'M j, Y · g:i a', $start ) : '',
					'interviewers'        => $interviewers,
					// IDs (not just display names) so the drawer's edit form can
					// pre-check the interviewer boxes.
					'interviewer_ids'     => array_values( array_map( 'intval', (array) $interviewer_ids ) ),
					// The stored interviewers the roster guard still accepts,
					// with names, so the edit form can seed and RENDER a
					// checkbox for each one without consulting the capped
					// picker. See the note at the top of this method.
					'interviewer_options' => $options,
				);

				// Internal staff commentary, so the edit form can seed the
				// field instead of blanking it on every save. Staff-only by
				// construction: this payload is behind `view_applications`
				// plus object authz, and the candidate's own calendar
				// document omits notes on purpose (see send_invites()).
				$item['notes']          = PlainText::from_html( $row['notes'] ?? '' );
				$item['can_reschedule'] = 'scheduled' === $row['status'];

				return $item;
			},
			$rows
		);
	}

	/**
	 * Send calendar invites (REQUEST) or cancellations (CANCEL) to all attendees.
	 *
	 * @param array<string, mixed> $interview Interview row (with scheduled_at set).
	 * @param string               $method    REQUEST or CANCEL.
	 * @return void
	 */
	private function send_invites( array $interview, $method ) {
		$start = ! empty( $interview['scheduled_at'] ) ? strtotime( $interview['scheduled_at'] . ' UTC' ) : 0;
		if ( $start <= 0 ) {
			return;
		}

		$organizer = $this->organizer_identity( (int) ( $interview['organizer_id'] ?? 0 ) );
		$attendees = $this->attendees( $interview );

		// One event, two documents. The notes are internal staff commentary
		// (agenda, salary, "manager said no"): the HTML body, the page where a
		// candidate picks a time and the candidate's .ics download all omit them on purpose, and this
		// invite used to be the one path that mailed them to the candidate
		// along with everyone else. Identity (UID + SEQUENCE) stays shared, so
		// both audiences still accept into the SAME calendar entry.
		$event = array(
			'uid'       => (string) $interview['ics_uid'],
			'sequence'  => (int) $interview['sequence'],
			'method'    => $method,
			'summary'   => $this->summary( $interview ),
			'location'  => (string) $interview['location'],
			'start'     => $start,
			'duration'  => (int) $interview['duration'],
			'dtstamp'   => time(),
			'organizer' => $organizer,
			'attendees' => $attendees,
		);

		$notes         = (string) $interview['notes'];
		$candidate_ics = Ics::document( $event );
		// Ics::document() omits DESCRIPTION entirely when it is empty, so with
		// no notes the two documents are identical and only one is built.
		$staff_ics = '' !== $notes
			? Ics::document( array_merge( $event, array( 'description' => $notes ) ) )
			: $candidate_ics;

		// Everything from here down is rendered text, so it runs in the SITE's
		// language rather than the language of whoever scheduled the interview.
		// `wp_date()` is in here too: it localises month and day names, so
		// without the pin a candidate could be told their interview is on
		// "יום שלישי" purely because a Hebrew-speaking colleague booked it. See
		// {@see \Vakanssi\Modules\Email\Mailer::in_site_locale()}.
		$this->last_invite_result = Mailer::in_site_locale(
			function () use ( $interview, $method, $organizer, $attendees, $start, $candidate_ics, $staff_ics ) {
				$is_cancel = 'CANCEL' === $method;
				$when      = wp_date( 'l, F j, Y \a\t g:i a', $start ) . ' (' . wp_timezone_string() . ')';
				$subject   = $is_cancel
					/* translators: %s: job title. */
					? sprintf( __( 'Interview canceled: %s', 'vakanssi' ), $interview['job_title'] )
					/* translators: %s: job title. */
					: sprintf( __( 'Interview scheduled: %s', 'vakanssi' ), $interview['job_title'] );

				$intro = $is_cancel
					? __( 'This interview has been canceled:', 'vakanssi' )
					: __( 'An interview has been scheduled:', 'vakanssi' );

				$body = $this->wrap_email(
					'<p>' . esc_html( $intro ) . '</p>' .
					'<p><strong>' . esc_html( $this->summary( $interview ) ) . '</strong><br>' .
					esc_html( $when ) .
					( '' !== (string) $interview['location'] ? '<br>' . esc_html( $interview['location'] ) : '' ) .
					'</p>'
				);

				$template = $is_cancel ? 'interview_cancel' : 'interview_invite';

				$sent   = 0;
				$failed = 0;
				foreach ( $attendees as $attendee ) {
					$ics = empty( $attendee['is_candidate'] ) ? $staff_ics : $candidate_ics;
					if ( $this->mail_with_invite( $attendee['email'], $subject, $body, $ics, $organizer['email'], (int) $interview['application_id'], $template ) ) {
						++$sent;
					} else {
						++$failed;
					}
				}

				return array(
					'sent'   => $sent,
					'failed' => $failed,
				);
			}
		);
	}

	/**
	 * Send one HTML email, attaching the .ics as the calendar part when provided.
	 *
	 * A thin adapter now. This used to be a near-verbatim copy of another
	 * module's invite mailer, both of them reimplementing what {@see Mailer::send_message()} already did
	 * because neither could attach an `.ics` through it. The cost of that copy was
	 * not the duplication itself: it was that everything the shared path gained
	 * had to be added here too, or silently miss interview mail. It missed the
	 * `vakanssi/email/send_args` filter (so a site rerouting all mail still sent
	 * live invites), both `vakanssi/email/sent` and `vakanssi/email/failed` (so
	 * failure alerting was blind to exactly the sends a recruiter most needs to
	 * hear about), and it needed its own copy of the module gate.
	 *
	 * The organiser stays the Reply-To: an answer to an invite belongs with the
	 * person who scheduled it, not the generic mailbox.
	 *
	 * @param string $to             Recipient.
	 * @param string $subject        Subject.
	 * @param string $body           HTML body.
	 * @param string $ics            iCalendar document (empty to skip).
	 * @param string $reply_to       Reply-to address.
	 * @param int    $application_id Application id, for logging (0 = not logged unless template set).
	 * @param string $template       Email-log template label (empty = don't log).
	 * @return bool
	 */
	private function mail_with_invite( $to, $subject, $body, $ics, $reply_to, $application_id = 0, $template = '' ) {
		return ( new Mailer() )->send_message(
			$to,
			$subject,
			$body,
			(int) $application_id,
			(string) $template,
			array(
				'reply_to' => $reply_to,
				'ics'      => $ics,
			)
		);
	}

	/**
	 * Resolve the organiser's calendar identity (name + email).
	 *
	 * @param int $organizer_id User id.
	 * @return array{email:string, name:string}
	 */
	private function organizer_identity( $organizer_id ) {
		$user = $organizer_id ? get_userdata( $organizer_id ) : false;

		return array(
			'email' => $user && is_email( $user->user_email ) ? $user->user_email : (string) get_option( 'admin_email' ),
			'name'  => $user ? $user->display_name : get_bloginfo( 'name' ),
		);
	}

	/**
	 * The candidate's LIVE contact identity for an interview, resolved from
	 * `candidate_id` at send time.
	 *
	 * ## Why the stored column is not the recipient
	 *
	 * `interviews.candidate_email` / `candidate_name` are written ONCE, by
	 * the insert ({@see schedule()}),
	 * and no code path anywhere updates them afterwards. The real address is
	 * editable for the whole life of the record: `CandidateContactService`
	 * rewrites `candidates.email` from the drawer, and every other candidate
	 * mail reads that live value. So the two identities diverge silently the
	 * moment a recruiter corrects a mistyped address, and every later "Resend
	 * invite" / "Reschedule" / "Cancel" kept mailing the candidate's full name,
	 * the job title, the interview time and the interviewer roster to the stranger who owns
	 * the typo'd mailbox, logging each one `sent` in the drawer timeline.
	 *
	 * ## What the stored columns are still for
	 *
	 * Two things, neither of which is addressing an outgoing message:
	 *
	 * 1. **The fallback below.** An interview whose candidate row has gone
	 *    (a hard delete, or a legacy row inserted with `candidate_id = 0`
	 *    before that column was populated) has no live identity left, so the
	 *    snapshot is all there is to name the attendee with.
	 * 2. **History.** The snapshot records who the interview was booked for at
	 *    the time it was booked, which the drawer timeline and an audit read
	 *    back.
	 *
	 * The fallback is deliberately NOT taken when the live row exists but its
	 * email is blank: that is what GDPR erasure and the retention purge leave
	 * behind ({@see \Vakanssi\Modules\Privacy\RetentionService}, which blanks
	 * `candidates.email`), and resurrecting the snapshot there would mail an
	 * erased candidate. Blank means "do not send", and `is_email()` at every
	 * call site enforces it.
	 *
	 * Email and name are always taken from the SAME source, so a resolved
	 * recipient can never be a new address under the old person's name.
	 *
	 * @param array<string, mixed> $interview Interview row.
	 * @return array{email:string, name:string}
	 */
	public static function candidate_recipient( array $interview ) {
		$candidate_id = (int) ( $interview['candidate_id'] ?? 0 );

		if ( $candidate_id > 0 ) {
			$candidate = ( new CandidateRepository() )->find( $candidate_id );
			if ( $candidate ) {
				return array(
					'email' => (string) ( $candidate['email'] ?? '' ),
					'name'  => trim( (string) ( $candidate['first_name'] ?? '' ) . ' ' . (string) ( $candidate['last_name'] ?? '' ) ),
				);
			}
		}

		return array(
			'email' => (string) ( $interview['candidate_email'] ?? '' ),
			'name'  => (string) ( $interview['candidate_name'] ?? '' ),
		);
	}

	/**
	 * Build the attendee list (candidate + interviewers) with names.
	 *
	 * Each row carries `is_candidate`, because the candidate and the staff
	 * attendees are mailed DIFFERENT calendar documents — see
	 * {@see send_invites()}. `Ics::document()` reads only `email` and `name`
	 * from these rows, so the extra key never reaches the ATTENDEE property.
	 *
	 * @param array<string, mixed> $interview Interview row.
	 * @return array<int, array{email:string, name:string, is_candidate:bool}>
	 */
	private function attendees( array $interview ) {
		$attendees = array();

		// The candidate is added separately from — and is never validated
		// against — the interviewer roster; they are always a legitimate
		// attendee of their own interview.
		$candidate = self::candidate_recipient( $interview );
		if ( is_email( $candidate['email'] ) ) {
			$attendees[] = array(
				'email'        => $candidate['email'],
				'name'         => $candidate['name'],
				'is_candidate' => true,
			);
		}

		$ids = json_decode( (string) $interview['interviewers'], true );
		// Belt-and-braces (P0-3): write-time validation (schedule()/update_details())
		// already rejects non-roster ids, but a historical row inserted before this
		// guard existed — or written directly — could still carry one. Never mail
		// candidate PII to a WordPress user who isn't on the hiring roster.
		$ids = InterviewerRoster::valid_ids( (array) $ids );
		foreach ( $ids as $uid ) {
			$user = get_userdata( $uid );
			if ( $user && is_email( $user->user_email ) ) {
				$attendees[] = array(
					'email'        => $user->user_email,
					'name'         => $user->display_name,
					'is_candidate' => false,
				);
			}
		}

		return $attendees;
	}

	/**
	 * Human summary line for an interview ("Phone screen — Senior PHP Engineer").
	 *
	 * @param array<string, mixed> $interview Interview row.
	 * @return string
	 */
	private function summary( array $interview ) {
		$title = (string) ( $interview['title'] ?? '' );
		$job   = (string) ( $interview['job_title'] ?? '' );

		if ( '' !== $title && '' !== $job ) {
			return $title . ' · ' . $job;
		}

		return '' !== $title ? $title : $job;
	}

	/**
	 * Normalise the interview mode to a known value.
	 *
	 * Delegates to {@see InterviewSettings::clean_mode()}, which owns the list.
	 * This used to spell the three modes out again, so the settings screen and
	 * the write path each had their own copy of what a mode is.
	 *
	 * @param string $mode Raw mode.
	 * @return string
	 */
	private function clean_mode( $mode ) {
		return InterviewSettings::clean_mode( $mode );
	}

	/**
	 * Wrap interview email HTML in the shared branded email shell, so interview
	 * invites/cancellations match confirmation, rejection, and ad-hoc mail.
	 *
	 * @param string $inner Inner HTML (trusted, built above).
	 * @return string
	 */
	private function wrap_email( $inner ) {
		return ( new EmailTemplates() )->shell( $inner );
	}
}
