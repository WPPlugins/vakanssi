<?php
/**
 * Interview scheduling REST controller.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Rest\Routes;

use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\InterviewRepository;
use Vakanssi\Modules\Interviews\InterviewService;
use Vakanssi\Modules\Interviews\InterviewSettings;
use Vakanssi\Rest\AbstractController;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\LocalTime;
use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `vakanssi/v1` routes for recruiter-driven interviews:
 *   GET  /applications/{id}/interviews          — this application's interviews (object-authz).
 *   POST /applications/{id}/interviews          — schedule a fixed-time interview (object-authz).
 *   POST /interviews/{id}/cancel                — cancel + notify (object-authz).
 *   POST /interviews/{id}/reschedule            — new time + re-notify (object-authz).
 *
 * Registered by the Interviews module.
 *
 * The read is object-authorized through the {@see \Vakanssi\Security\AuthorizationPolicy}
 * and its `vakanssi/authz/can` filter — not capability-only — so per-application
 * scoping (a site's own `vakanssi/authz/can` hook) is honoured and one team
 * cannot read another's interviews.
 */
final class InterviewsController extends AbstractController {

	/**
	 * Earliest Unix timestamp a bare integer `start`/`when` may carry:
	 * 2000-01-01. Below this the value is not a time somebody meant, it is what
	 * `absint()` made of something else. See {@see self::requested_start()}.
	 *
	 * A plain integer, not an expression over a core constant: class constants
	 * are evaluated when the class is loaded, and a core constant that is not
	 * defined yet at that point fatals the whole module (the same reason
	 * {@see \Vakanssi\Modules\Intake\SpamGuard::STALE_WINDOW} is spelled out).
	 *
	 * @var int
	 */
	const START_FLOOR = 946684800;

	/**
	 * How far ahead of now a bare integer `start`/`when` may point: 10 years.
	 * Past that, the value is not an interview date. Plain integer for the same
	 * reason as {@see self::START_FLOOR}.
	 *
	 * @var int
	 */
	const START_CEILING_AHEAD = 315360000;

	/**
	 * {@inheritDoc}
	 */
	public function register() {
		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/interviews',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => $this->require_object_cap( 'view_applications' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => $this->can_schedule( 'id' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/interviews/(?P<id>\d+)/cancel',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel' ),
				'permission_callback' => $this->can_cancel(),
				'args'                => array( 'expected_status' => $this->expected_status_arg() ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/interviews/(?P<id>\d+)/reschedule',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reschedule' ),
				'permission_callback' => $this->can_reschedule(),
				'args'                => array( 'expected_status' => $this->expected_status_arg() ),
			)
		);

		// Re-send the calendar invite (candidate lost the .ics) without changing
		// the time. Same permission shape as cancel/reschedule.
		register_rest_route(
			self::NAMESPACE,
			'/interviews/(?P<id>\d+)/resend',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resend' ),
				'permission_callback' => $this->can_cancel(),
			)
		);

		// Mark a scheduled interview as completed. Same permission shape as cancel.
		register_rest_route(
			self::NAMESPACE,
			'/interviews/(?P<id>\d+)/complete',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'complete' ),
				'permission_callback' => $this->can_cancel(),
				'args'                => array( 'expected_status' => $this->expected_status_arg() ),
			)
		);

		// Update a scheduled interview's details (interviewers/mode/location/etc.);
		// the time is handled separately by /reschedule.
		register_rest_route(
			self::NAMESPACE,
			'/interviews/(?P<id>\d+)/update',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update' ),
				'permission_callback' => $this->can_reschedule(),
				'args'                => array( 'expected_status' => $this->expected_status_arg() ),
			)
		);
	}

	/**
	 * The start time a write is asking for, in Unix seconds.
	 *
	 * Prefers the `<name>_local` wall-clock string ("2026-12-15T10:00", exactly
	 * what an `<input type="datetime-local">` submits) and resolves it against
	 * the site's timezone with {@see LocalTime::to_timestamp()}, which knows the
	 * offset that applies ON THAT DATE.
	 *
	 * The islands used to do this conversion themselves, subtracting
	 * `get_option( 'gmt_offset' )` — the site's offset TODAY. On any site with a
	 * named timezone, an interview booked across a daylight-saving changeover
	 * was therefore stored an hour from what the recruiter typed, and the `.ics`,
	 * the invite email and every page that shows the time all repeated it. Storage and display
	 * were correct the whole time; only the conversion was in a layer that could
	 * not know the answer.
	 *
	 * The bare integer parameter is still accepted and still means an absolute
	 * Unix timestamp, so an existing API client (and the frozen v1 contract) is
	 * unaffected. It is the fallback, not the preference: a caller sending both
	 * means the wall-clock one.
	 *
	 * That fallback is range-checked because `absint()` turns ANYTHING into a
	 * number, and the number it produces is usually not a time. A caller sending
	 * an ISO 8601 string got `2026`, a negative offset got `5`, and both
	 * scheduled a real interview at the start of 1970 and then EMAILED THE
	 * CANDIDATE that date; an overflowing value produced a year-3170843 date that
	 * MySQL stored as `0000-00-00 00:00:00` after logging a database error from
	 * the duplicate lookup. Anything outside the window a real interview can fall
	 * in is not a timestamp, so it fails closed to 0 and the service answers
	 * "An interview needs a start time." (0 and non-numeric strings already did.)
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Integer parameter name (`start`, `when`).
	 * @return int Unix timestamp, or 0 when neither parameter yields one.
	 */
	private function requested_start( \WP_REST_Request $request, $param ) {
		$local = LocalTime::to_timestamp( $request->get_param( $param . '_local' ) );
		if ( $local > 0 ) {
			return $local;
		}

		$start = absint( $request->get_param( $param ) );
		if ( $start < self::START_FLOOR || $start > time() + self::START_CEILING_AHEAD ) {
			return 0;
		}

		return $start;
	}

	/**
	 * Route-arg schema for the optional `expected_status` optimistic-concurrency
	 * precondition shared by cancel/complete/reschedule/update: the status the
	 * caller last saw the interview in. No default on purpose — absent means no
	 * precondition (legacy last-write-wins/idempotent behaviour); a live
	 * mismatch is reported as a `vakanssi_conflict` (409) before the compare-
	 * and-swap write is attempted, mirroring `/applications/{id}/move`'s
	 * `expected_from_stage_id` and `/applications/{id}/details`'s
	 * `expected_updated_at`.
	 *
	 * @return array<string, mixed>
	 */
	private function expected_status_arg() {
		return array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		);
	}

	/**
	 * Permission callback: capability + object-authz to schedule on an application.
	 *
	 * @param string $param Request param holding the application id.
	 * @return callable
	 */
	private function can_schedule( $param ) {
		$authz = $this->service( 'authz' );

		return static function ( \WP_REST_Request $request ) use ( $authz, $param ) {
			if ( ! current_user_can( Capabilities::SCHEDULE_INTERVIEW ) ) {
				return new \WP_Error( 'vakanssi_forbidden', __( 'You do not have permission to schedule interviews.', 'vakanssi' ), array( 'status' => rest_authorization_required_code() ) );
			}
			if ( ! $authz->can( get_current_user_id(), 'schedule_interview', absint( $request[ $param ] ) ) ) {
				return new \WP_Error( 'vakanssi_forbidden', __( 'You do not have permission to schedule interviews for this candidate.', 'vakanssi' ), array( 'status' => rest_authorization_required_code() ) );
			}

			return true;
		};
	}

	/**
	 * Permission callback for cancel: resolves the interview's application first.
	 *
	 * @return callable
	 */
	private function can_cancel() {
		$authz = $this->service( 'authz' );

		return static function ( \WP_REST_Request $request ) use ( $authz ) {
			if ( ! current_user_can( Capabilities::SCHEDULE_INTERVIEW ) ) {
				return new \WP_Error( 'vakanssi_forbidden', __( 'You do not have permission to cancel interviews.', 'vakanssi' ), array( 'status' => rest_authorization_required_code() ) );
			}
			$interview = ( new InterviewRepository() )->find( absint( $request['id'] ) );
			if ( ! $interview ) {
				return new \WP_Error( 'vakanssi_not_found', __( 'Interview not found.', 'vakanssi' ), array( 'status' => 404 ) );
			}
			if ( ! $authz->can( get_current_user_id(), 'schedule_interview', (int) $interview['application_id'] ) ) {
				return new \WP_Error( 'vakanssi_forbidden', __( 'You do not have permission to cancel this interview.', 'vakanssi' ), array( 'status' => rest_authorization_required_code() ) );
			}

			return true;
		};
	}

	/**
	 * Permission callback for reschedule: resolves the interview's application first.
	 *
	 * @return callable
	 */
	private function can_reschedule() {
		$authz = $this->service( 'authz' );

		return static function ( \WP_REST_Request $request ) use ( $authz ) {
			if ( ! current_user_can( Capabilities::SCHEDULE_INTERVIEW ) ) {
				return new \WP_Error( 'vakanssi_forbidden', __( 'You do not have permission to reschedule interviews.', 'vakanssi' ), array( 'status' => rest_authorization_required_code() ) );
			}
			$interview = ( new InterviewRepository() )->find( absint( $request['id'] ) );
			if ( ! $interview ) {
				return new \WP_Error( 'vakanssi_not_found', __( 'Interview not found.', 'vakanssi' ), array( 'status' => 404 ) );
			}
			if ( ! $authz->can( get_current_user_id(), 'schedule_interview', (int) $interview['application_id'] ) ) {
				return new \WP_Error( 'vakanssi_forbidden', __( 'You do not have permission to reschedule this interview.', 'vakanssi' ), array( 'status' => rest_authorization_required_code() ) );
			}

			return true;
		};
	}

	/**
	 * GET — this application's interviews.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function index( \WP_REST_Request $request ) {
		$id = absint( $request['id'] );
		if ( ! ( new ApplicationRepository() )->find( $id ) ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		return new \WP_REST_Response( array( 'interviews' => ( new InterviewService() )->build_payload( $id ) ), 200 );
	}

	/**
	 * POST — schedule a fixed-time interview.
	 *
	 * Candidate identity is derived server-side from the application, never trusted
	 * from the request body.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ) {
		$id          = absint( $request['id'] );
		$application = ( new ApplicationRepository() )->find( $id );
		if ( ! $application ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$candidate = $this->candidate_identity( (int) $application['candidate_id'] );

		$input = array(
			'application_id'  => $id,
			'candidate_id'    => (int) $application['candidate_id'],
			'candidate_name'  => $candidate['name'],
			'candidate_email' => $candidate['email'],
			'job_title'       => (string) $application['job_title'],
			'stage_id'        => (int) $application['stage_id'],
			'title'           => sanitize_text_field( (string) $request->get_param( 'title' ) ),
			'mode'            => sanitize_key( (string) $request->get_param( 'mode' ) ),
			'location'        => sanitize_text_field( (string) $request->get_param( 'location' ) ),
			'duration'        => InterviewSettings::requested_duration( $request->get_param( 'duration' ) ),
			'notes'           => sanitize_textarea_field( (string) $request->get_param( 'notes' ) ),
			'interviewers'    => array_map( 'absint', (array) $request->get_param( 'interviewers' ) ),
			'start'           => $this->requested_start( $request, 'start' ),
		);

		$service = new InterviewService();
		$result  = $service->schedule( $input, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			if ( 'vakanssi_conflict' === $result->get_error_code() ) {
				$current = array( 'interviews' => ( new InterviewService() )->build_payload( $id ) );
				return $this->conflict_response( $result, $current, 'interview', 0 );
			}
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}

		return new \WP_REST_Response( $this->with_invite_summary( array( 'interviews' => ( new InterviewService() )->build_payload( $id ) ), $service ), 201 );
	}

	/**
	 * POST — cancel an interview and notify attendees.
	 *
	 * Cancelling twice is idempotent (both requests get 200 with the current
	 * payload) unless the caller passes `expected_status` and it no longer
	 * matches the live row, in which case this reports the same 409
	 * `vakanssi_conflict` shape every other conflict-producing route does.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel( \WP_REST_Request $request ) {
		$interview = ( new InterviewRepository() )->find( absint( $request['id'] ) );
		if ( ! $interview ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Interview not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$service = new InterviewService();
		$result  = $service->cancel( (int) $interview['id'], $request->get_param( 'expected_status' ) );

		if ( is_wp_error( $result ) && 'vakanssi_conflict' === $result->get_error_code() ) {
			$current = array( 'interviews' => ( new InterviewService() )->build_payload( (int) $interview['application_id'] ) );
			return $this->conflict_response( $result, $current, 'interview', (int) $interview['id'] );
		}

		$payload = array( 'interviews' => ( new InterviewService() )->build_payload( (int) $interview['application_id'] ) );
		return new \WP_REST_Response( $this->with_invite_summary( $payload, $service ), 200 );
	}

	/**
	 * POST — re-send a scheduled interview's calendar invite.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function resend( \WP_REST_Request $request ) {
		$interview = ( new InterviewRepository() )->find( absint( $request['id'] ) );
		if ( ! $interview ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Interview not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}
		if ( 'scheduled' !== $interview['status'] ) {
			return new \WP_Error( 'vakanssi_bad_state', __( 'Only a scheduled interview can have its invite resent.', 'vakanssi' ), array( 'status' => 409 ) );
		}

		$service = new InterviewService();
		// Re-read inside: an interview canceled or completed since the check
		// above gets no invite.
		if ( ! $service->send_scheduled_invite( $interview ) ) {
			return new \WP_Error( 'vakanssi_bad_state', __( 'Only a scheduled interview can have its invite resent.', 'vakanssi' ), array( 'status' => 409 ) );
		}

		$payload = array( 'interviews' => ( new InterviewService() )->build_payload( (int) $interview['application_id'] ) );
		return new \WP_REST_Response( $this->with_invite_summary( $payload, $service ), 200 );
	}

	/**
	 * POST — mark a scheduled interview as completed.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function complete( \WP_REST_Request $request ) {
		$interview = ( new InterviewRepository() )->find( absint( $request['id'] ) );
		if ( ! $interview ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Interview not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$result = ( new InterviewService() )->complete( (int) $interview['id'], $request->get_param( 'expected_status' ) );
		if ( is_wp_error( $result ) ) {
			if ( 'vakanssi_conflict' === $result->get_error_code() ) {
				$current = array( 'interviews' => ( new InterviewService() )->build_payload( (int) $interview['application_id'] ) );
				return $this->conflict_response( $result, $current, 'interview', (int) $interview['id'] );
			}
			$result->add_data( array( 'status' => 409 ) );
			return $result;
		}

		return new \WP_REST_Response( array( 'interviews' => ( new InterviewService() )->build_payload( (int) $interview['application_id'] ) ), 200 );
	}

	/**
	 * POST — update a scheduled interview's details (everything but the time).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		$interview = ( new InterviewRepository() )->find( absint( $request['id'] ) );
		if ( ! $interview ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Interview not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		// Null when absent. For a null the service keeps the stored value of
		// that field (title, mode, location, duration, interviewers, notes). A
		// value that is present is cleaned exactly as schedule() cleans the
		// same field; an empty `interviewers` array still means "nobody".
		$title        = $request->get_param( 'title' );
		$mode         = $request->get_param( 'mode' );
		$location     = $request->get_param( 'location' );
		$duration     = $request->get_param( 'duration' );
		$interviewers = $request->get_param( 'interviewers' );

		$service = new InterviewService();
		$result  = $service->update_details(
			(int) $interview['id'],
			array(
				'title'        => self::unchanged_or( $title, $interview['title'], 'sanitize_text_field' ),
				'mode'         => null === $mode ? null : sanitize_key( (string) $mode ),
				'location'     => self::unchanged_or( $location, $interview['location'], 'sanitize_text_field' ),
				'duration'     => null === $duration ? null : absint( $duration ),
				'interviewers' => null === $interviewers ? null : (array) $interviewers,
				// Passed through as null when absent so the service can tell
				// "clear the notes" from "this caller does not manage notes".
				'notes'        => self::unchanged_or( $request->get_param( 'notes' ), $interview['notes'] ?? '', 'sanitize_textarea_field' ),
			),
			$request->get_param( 'expected_status' )
		);
		if ( is_wp_error( $result ) ) {
			if ( 'vakanssi_conflict' === $result->get_error_code() ) {
				$current = array( 'interviews' => ( new InterviewService() )->build_payload( (int) $interview['application_id'] ) );
				return $this->conflict_response( $result, $current, 'interview', (int) $interview['id'] );
			}
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}

		$payload = array( 'interviews' => ( new InterviewService() )->build_payload( (int) $interview['application_id'] ) );
		return new \WP_REST_Response( $this->with_invite_summary( $payload, $service ), 200 );
	}

	/**
	 * A field the edit form sent back, cleaned the way schedule() cleans it,
	 * unless it is exactly what the form was shown.
	 *
	 * The drawer is given each text field decoded (InterviewService's payload),
	 * and its form posts every field on every save. Cleaning that again is not
	 * lossless: notes stored as the text `&lt;b&gt;` are shown as `<b>`, and
	 * sanitize_textarea_field() then strips them as a tag. Changing only the
	 * length would delete them. A value equal to the decoded stored one is the
	 * stored one, so it is kept as stored.
	 *
	 * @param mixed    $sent      Request value, or null when absent.
	 * @param mixed    $stored    Stored value.
	 * @param callable $sanitizer sanitize_text_field or sanitize_textarea_field.
	 * @return string|null Null when absent.
	 */
	private static function unchanged_or( $sent, $stored, $sanitizer ) {
		if ( null === $sent ) {
			return null;
		}
		if ( PlainText::from_html( $stored ) === (string) $sent ) {
			return (string) $stored;
		}

		return (string) call_user_func( $sanitizer, (string) $sent );
	}

	/**
	 * POST — reschedule an interview to a new time and re-notify attendees.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reschedule( \WP_REST_Request $request ) {
		$interview = ( new InterviewRepository() )->find( absint( $request['id'] ) );
		if ( ! $interview ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Interview not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$service = new InterviewService();
		$result  = $service->reschedule( (int) $interview['id'], $this->requested_start( $request, 'when' ), $request->get_param( 'expected_status' ) );
		if ( is_wp_error( $result ) ) {
			if ( 'vakanssi_conflict' === $result->get_error_code() ) {
				$current = array( 'interviews' => ( new InterviewService() )->build_payload( (int) $interview['application_id'] ) );
				return $this->conflict_response( $result, $current, 'interview', (int) $interview['id'] );
			}
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}

		$payload = array( 'interviews' => ( new InterviewService() )->build_payload( (int) $interview['application_id'] ) );
		return new \WP_REST_Response( $this->with_invite_summary( $payload, $service ), 200 );
	}

	/**
	 * The application an /interviews/{id} write belongs to, so the
	 * write-answer rule (AbstractController::write_answer_rule()) covers it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return int
	 */
	protected function application_of( \WP_REST_Request $request ) {
		if ( 0 !== strpos( (string) $request->get_route(), '/' . self::NAMESPACE . '/interviews/' ) ) {
			return parent::application_of( $request );
		}
		$interview = ( new InterviewRepository() )->find( absint( $request['id'] ) );

		return $interview ? (int) $interview['application_id'] : 0;
	}

	/**
	 * Add the invite-delivery summary (Q2) — `invites_sent` / `invites_failed` —
	 * onto a create/update response payload, from the same {@see InterviewService}
	 * instance that just ran the send, so the caller can tell "scheduled, all
	 * invites sent" from "scheduled, but some failed" without polling the email
	 * log. Observability only: mail failure never fails the write, and failures
	 * are already logged per-recipient to `vakanssi_emails`.
	 *
	 * @param array<string, mixed> $payload Response payload so far.
	 * @param InterviewService     $service The instance that performed the write.
	 * @return array<string, mixed>
	 */
	private function with_invite_summary( array $payload, InterviewService $service ) {
		$summary = $service->last_invite_result();

		$payload['invites_sent']   = $summary['sent'];
		$payload['invites_failed'] = $summary['failed'];

		return $payload;
	}

	/**
	 * Resolve a candidate's display name + email.
	 *
	 * Was a hand-rolled `$wpdb->get_row()`, when the repository already owns
	 * that question.
	 *
	 * @param int $candidate_id Candidate id.
	 * @return array{name:string, email:string}
	 */
	private function candidate_identity( $candidate_id ) {
		return ( new CandidateRepository() )->identity( $candidate_id );
	}
}
