<?php
/**
 * Email notification triggers.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Email;

use Vakanssi\Modules\Pipeline\ApplicationShape;
use Vakanssi\Modules\Pipeline\InboxPage;

use Vakanssi\Audit\AuditLogger;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\EmailRepository;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Support\JobTitle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connects pipeline events to templated emails: a confirmation to the applicant
 * and a notice to the hiring team on apply, and a rejection or offer email when a
 * candidate is moved into a "lost" or "won" stage. Intermediate moves send
 * nothing by default (to avoid noise).
 */
class Notifications {

	/**
	 * Sends queued for delivery on shutdown. Each entry is the argument list
	 * for {@see Mailer::send()}: template key, recipient, context, application id.
	 *
	 * @var array<int, array{0:string, 1:string, 2:array<string, string>, 3:int}>
	 */
	private $deferred = array();

	/**
	 * Applications whose applicant confirmation was queued during this request.
	 *
	 * Read by the apply handler through {@see confirmation_queued()} so the
	 * page a candidate lands on only says a confirmation email is coming when
	 * one actually is: a re-apply to the same role fires no `created` hook,
	 * and `vakanssi/email/notify_applicant` can suppress the send.
	 *
	 * @var array<int, true>
	 */
	private static $confirmation_queued = array();

	/**
	 * @var Mailer
	 */
	private $mailer;

	/**
	 * @var StageService
	 */
	private $stages;

	/**
	 * @var ApplicationRepository
	 */
	private $applications;

	/**
	 * @var CandidateRepository
	 */
	private $candidates;

	/**
	 * Constructor.
	 *
	 * @param Mailer|null                $mailer       Mailer.
	 * @param StageService|null          $stages       Stage service.
	 * @param ApplicationRepository|null $applications Application repo.
	 * @param CandidateRepository|null   $candidates   Candidate repo.
	 */
	public function __construct( ?Mailer $mailer = null, ?StageService $stages = null, ?ApplicationRepository $applications = null, ?CandidateRepository $candidates = null ) {
		$this->mailer       = $mailer ? $mailer : new Mailer();
		$this->stages       = $stages ? $stages : new StageService();
		$this->applications = $applications ? $applications : new ApplicationRepository();
		$this->candidates   = $candidates ? $candidates : new CandidateRepository();
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'vakanssi/application/created', array( $this, 'on_created' ), 20, 3 );
		add_action( 'vakanssi/application/stage_changed', array( $this, 'on_stage_changed' ), 20, 4 );
	}

	/**
	 * Send confirmation + recruiter notice when an application is captured.
	 *
	 * @param int                  $application_id Application id.
	 * @param int                  $candidate_id   Candidate id.
	 * @param array<string, mixed> $data           Submission data.
	 * @return void
	 */
	public function on_created( $application_id, $candidate_id, $data ) {
		// $template_key is '' here (not 'confirmation'): this ONE context build
		// is reused below for BOTH the 'confirmation' and 'recruiter_notification'
		// deferred sends, so no single template key is accurate for it.
		$context   = $this->recruiter_context( $this->context_from_data( $data, (int) $application_id, '' ), (int) $application_id, $data );
		$applicant = isset( $data['email'] ) ? sanitize_email( $data['email'] ) : '';

		/**
		 * Whether to send the applicant the confirmation email on capture.
		 * Manual, staff-created applications (Hiring → Add Application) suppress
		 * it — the candidate did not apply themselves, so a "thanks for applying"
		 * would be confusing.
		 *
		 * @param bool                 $notify         True to send (default).
		 * @param int                  $application_id Application id.
		 * @param array<string, mixed> $data           Submission data.
		 */
		if ( $applicant && apply_filters( 'vakanssi/email/notify_applicant', true, (int) $application_id, $data ) ) {
			$this->defer_send( 'confirmation', $applicant, $context, (int) $application_id );
			self::$confirmation_queued[ (int) $application_id ] = true;
		}

		$this->defer_send(
			'recruiter_notification',
			$this->notify_address( isset( $data['job_id'] ) ? (int) $data['job_id'] : 0 ),
			self::staff_context( 'recruiter_notification', $context ),
			(int) $application_id
		);
	}

	/**
	 * Whether this request queued the applicant confirmation for an application.
	 *
	 * Queued, not delivered: the send happens on shutdown, and Mailer::send()
	 * still refuses it when the template or the Email module is off, which
	 * callers check with {@see EmailTemplates::is_enabled()}. False when the
	 * Email module never booted, because then nothing hooked `created`.
	 *
	 * @param int $application_id Application id.
	 * @return bool
	 */
	public static function confirmation_queued( $application_id ) {
		return isset( self::$confirmation_queued[ (int) $application_id ] );
	}

	/**
	 * Add the recruiter-only merge values to a context.
	 *
	 * `recruiter_notification` is the one template that carries operational
	 * detail the candidate never sees: the applicant's contact details, where
	 * the application came from, and the deep link that renders the "Review
	 * application" button (which {@see EmailTemplates::body()} only emits when
	 * `application_url` is non-empty).
	 *
	 * This exists because those four values used to be assembled inline in
	 * {@see on_created()} and nowhere else, while {@see resend()} built its
	 * context from {@see context_from_records()} — which has none of them. A
	 * recruiter re-sending a team notification therefore received a message
	 * containing the literal text `{candidate_email}`, `{candidate_phone}` and
	 * `{source}`, with the Review button missing entirely. One builder, used by
	 * both paths, is the only way that stays fixed.
	 *
	 * Values are read from the stored records so a resend reflects the
	 * application as it is TODAY. `$data` (the original submission) wins when
	 * present, so the initial send is byte-for-byte what it always was.
	 *
	 * @param array<string, string> $context        Base merge context.
	 * @param int                   $application_id Application id.
	 * @param array<string, mixed>  $data           Submission data, when the caller has it.
	 * @return array<string, string>
	 */
	private function recruiter_context( array $context, $application_id, array $data = array() ) {
		$application_id = (int) $application_id;

		// The board is Applications' screen, and Email does not depend on it.
		// With Applications switched off that slug is not registered, so the
		// link goes nowhere: emit nothing and EmailTemplates::body() drops the
		// "Review application" button rather than mailing a button that cannot
		// review anything. (Mail already delivered is beyond reach here, which
		// is what UnavailableScreenRedirect exists to catch.)
		//
		// Deliberately a call-site guard, not a declared dependency. Declaring
		// email -> pipeline would stop applicant confirmations on a site with
		// no board: the edge would gate the whole mail stack behind
		// Applications.
		$context['application_url'] = vakanssi_module_active( 'pipeline' )
			? esc_url_raw(
				add_query_arg(
					array(
						'page' => InboxPage::SLUG,
						'view' => 'board',
						'open' => $application_id,
					),
					admin_url( 'admin.php' )
				)
			)
			: '';

		$application = $this->applications->find( $application_id );
		$candidate   = $application && ! empty( $application['candidate_id'] )
			? $this->candidates->find( (int) $application['candidate_id'] )
			: null;

		$email = isset( $data['email'] ) ? sanitize_email( (string) $data['email'] ) : '';
		if ( '' === $email && $candidate ) {
			$email = sanitize_email( (string) ( $candidate['email'] ?? '' ) );
		}

		$phone = isset( $data['phone'] ) ? (string) $data['phone'] : '';
		if ( '' === $phone && $candidate ) {
			$phone = (string) ( $candidate['phone'] ?? '' );
		}

		$source = isset( $data['source'] ) ? (string) $data['source'] : '';
		if ( '' === $source && $application ) {
			$source = (string) ( $application['source'] ?? '' );
		}

		// Empty stays empty: this context is shared with the candidate's own
		// confirmation (and every resend), where a "Phone:" line with no phone
		// is dropped. The team's dash is added by staff_context() only.
		$context['candidate_email'] = $email;
		$context['candidate_phone'] = $phone;
		$context['source']          = '' !== $source ? self::source_name( $source ) : '';

		return $context;
	}

	/**
	 * The context for a staff template: an empty contact detail or source
	 * reads "—", so the team sees the field is empty rather than missing.
	 *
	 * An allowlist ({@see EmailTemplates::is_staff_template()}): any other
	 * template is treated as candidate-facing and keeps the empty value, so
	 * its "Phone: {candidate_phone}" line is dropped instead of reading
	 * "Phone: —".
	 *
	 * @param string                $template Template id or logged label.
	 * @param array<string, string> $context  Merge context.
	 * @return array<string, string>
	 */
	private static function staff_context( $template, array $context ) {
		if ( ! EmailTemplates::is_staff_template( $template ) ) {
			return $context;
		}
		foreach ( array( 'candidate_email', 'candidate_phone', 'source' ) as $tag ) {
			if ( '' === (string) ( $context[ $tag ] ?? '' ) ) {
				$context[ $tag ] = '—';
			}
		}

		return $context;
	}

	/**
	 * The name a person reads for a stored `source` value ("Careers page" for
	 * `native`), in the site's language. One application's own source, so it
	 * reads as the drawer shows it ({@see ApplicationShape::source_field()}):
	 * free text exactly as stored, never de-slugged. `{source}` reaches the
	 * team only; candidate emails leave it blank (EmailTemplates::STAFF_ONLY_TAGS).
	 *
	 * This context is built before the send, outside the locale switch that
	 * Mailer::send() puts around rendering, and a resend runs in wp-admin, in
	 * the clicking recruiter's profile language. Translating the name here in
	 * that language would put a Hebrew word in an English site's email, so the
	 * lookup gets its own pin.
	 *
	 * @param string $source Stored `source` value.
	 * @return string
	 */
	private static function source_name( $source ) {
		return (string) Mailer::in_site_locale(
			static function () use ( $source ) {
				return ApplicationShape::source_field( $source );
			}
		);
	}

	/**
	 * Queue a templated send for delivery on shutdown instead of sending it
	 * inside the triggering request. The applicant's form POST (and the
	 * recruiter's board move) must not block on SMTP round trips.
	 *
	 * @param string                $key            Template key.
	 * @param string                $to             Recipient address.
	 * @param array<string, string> $context        Merge context.
	 * @param int                   $application_id Application id (dedup key).
	 * @param bool                  $force          Send even if the template's automatic-send
	 *                                              flag is off (captured at queue time — the
	 *                                              triggering filter is gone by shutdown).
	 * @return void
	 */
	private function defer_send( $key, $to, array $context, $application_id, $force = false ) {
		if ( array() === $this->deferred ) {
			// Before any other flush at priority 100; whichever
			// runs first hands the response back via fastcgi_finish_request().
			add_action( 'shutdown', array( $this, 'flush_deferred' ), 99 );
		}

		$this->deferred[] = array( (string) $key, (string) $to, $context, (int) $application_id, (bool) $force );
	}

	/**
	 * Deliver all queued sends. Runs on shutdown, after the response has been
	 * handed back to the browser where the SAPI supports it.
	 *
	 * @return void
	 */
	public function flush_deferred() {
		if ( array() === $this->deferred ) {
			return;
		}

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}

		$queued         = $this->deferred;
		$this->deferred = array();

		// Bounded, so a batch that runs long stops on its own terms instead of
		// being killed partway with no record. See {@see Mailer::flush_deadline()}.
		$deadline = Mailer::flush_deadline();

		foreach ( $queued as $i => $send ) {
			if ( microtime( true ) >= $deadline ) {
				$this->record_unsent( array_slice( $queued, $i ) );
				return;
			}

			$this->mailer->send( $send[0], $send[1], $send[2], $send[3], ! empty( $send[4] ) );
		}
	}

	/**
	 * Write one audit row per message the flush ran out of time to send.
	 *
	 * Deliberately the audit log rather than the email log. A `vakanssi_emails`
	 * row asserts that a message was composed and handed to the mail layer, and
	 * these never were: inventing a row with a subject nobody rendered would make
	 * the log lie about its own contents, and would put a Resend button on a
	 * message that does not exist. An activity row says the true thing, lands on
	 * the timeline of the candidate who did not hear from us.
	 *
	 * The send is not lost either way: nothing claimed the dedupe slot, so the
	 * next automatic trigger for that application and template sends normally.
	 *
	 * @param array<int, array<int, mixed>> $remaining Queue entries not attempted.
	 * @return void
	 */
	private function record_unsent( array $remaining ) {
		$audit = new AuditLogger();

		foreach ( $remaining as $send ) {
			$application_id = isset( $send[3] ) ? (int) $send[3] : 0;
			if ( $application_id <= 0 ) {
				continue;
			}

			$audit->log(
				'application',
				$application_id,
				'email_not_sent_time',
				array( 'template' => (string) $send[0] )
			);
		}
	}

	/**
	 * Send a rejection or offer email when an application changes stage.
	 *
	 * @param int    $application_id Application id.
	 * @param int    $stage_id       Destination stage id.
	 * @param int    $from           Previous stage id.
	 * @param string $status         Derived status.
	 * @return void
	 */
	public function on_stage_changed( $application_id, $stage_id, $from, $status ) {
		/**
		 * Filter whether the automatic stage-change email (reject/offer) is sent.
		 *
		 * @param bool   $send           True to send (default).
		 * @param int    $application_id Application id.
		 * @param string $status         Derived status ('rejected'|'hired'|'active').
		 */
		if ( ! apply_filters( 'vakanssi/email/stage_notification', true, (int) $application_id, (string) $status ) ) {
			return;
		}

		$application = $this->applications->find( $application_id );
		if ( ! $application ) {
			return;
		}

		$candidate = $application['candidate_id'] ? $this->candidates->find( (int) $application['candidate_id'] ) : null;
		if ( ! $candidate || empty( $candidate['email'] ) ) {
			return;
		}

		// The status → template mapping matches the defer_send() calls below
		// exactly, so the filter sees the real template key this context is for.
		$template_key = 'rejected' === $status ? 'reject' : ( 'hired' === $status ? 'offer' : '' );
		$context      = $this->context_from_records( $application, $candidate, $stage_id, (int) $application_id, $template_key );

		/**
		 * Filter whether this stage-change email was explicitly requested by the
		 * user (e.g. "Send email & move" in the board/drawer modal). An explicit
		 * request sends even when the template's automatic-send flag is off.
		 *
		 * @param bool   $force          False by default (automatic flow).
		 * @param int    $application_id Application id.
		 * @param string $status         Derived status ('rejected'|'hired').
		 */
		$force = (bool) apply_filters( 'vakanssi/email/force_stage_notification', false, (int) $application_id, (string) $status );

		if ( 'rejected' === $status ) {
			$this->defer_send( 'reject', $candidate['email'], $context, (int) $application_id, $force );
		} elseif ( 'hired' === $status ) {
			$this->defer_send( 'offer', $candidate['email'], $context, (int) $application_id, $force );
		}
	}

	/**
	 * Send an ad-hoc message to a candidate (recruiter-composed, immediate).
	 *
	 * Renders the subject/body through the branded shell with merge tags, sends
	 * to the candidate's current email, and logs it so it appears in the drawer
	 * timeline. Not deferred — an explicit action wants immediate feedback.
	 *
	 * @param int    $application_id Application id.
	 * @param string $subject        Message subject.
	 * @param string $body           Message body (plain text; merge tags allowed).
	 * @return true|\WP_Error
	 */
	public function send_custom( $application_id, $subject, $body ) {
		if ( ! Mailer::sending_enabled() ) {
			return self::sending_disabled_error();
		}

		$subject = trim( wp_strip_all_tags( (string) $subject ) );
		$body    = trim( (string) $body );
		if ( '' === $subject || '' === $body ) {
			return new \WP_Error( 'vakanssi_empty_message', __( 'A subject and a message are required.', 'vakanssi' ), array( 'status' => 400 ) );
		}

		$application = $this->applications->find( (int) $application_id );
		if ( ! $application ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}
		$candidate = ! empty( $application['candidate_id'] ) ? $this->candidates->find( (int) $application['candidate_id'] ) : null;
		if ( ! $candidate || empty( $candidate['email'] ) ) {
			return new \WP_Error( 'vakanssi_no_recipient', __( 'This candidate has no email address to message.', 'vakanssi' ), array( 'status' => 400 ) );
		}

		// 'custom' matches the label Mailer::send_message() logs an ad-hoc
		// message under.
		$context = $this->context_from_records( $application, $candidate, (int) $application['stage_id'], (int) $application_id, 'custom' );

		// The candidate's own contact details are already in the context (see
		// context_from_records()). The two STAFF_ONLY_TAGS stay empty:
		// render_custom_*() scrubs them anyway, because this message is composed
		// by staff but ADDRESSED to the candidate, and a wp-admin deep link must
		// never reach one.

		// The recruiter's own words are their own words, but the shell around them
		// (the branded wrapper, its footer, the RTL direction) is rendered here,
		// so it follows the site rather than the recruiter's profile language.
		$templates = new EmailTemplates();
		$ok        = Mailer::in_site_locale(
			function () use ( $templates, $subject, $body, $context, $candidate, $application_id ) {
				return $this->mailer->send_message(
					(string) $candidate['email'],
					// Typed in the drawer and sent now: the ad-hoc renderers
					// keep a brace token no tag fills as typed.
					$templates->render_custom_subject( $subject, $context ),
					$templates->render_custom_body( $body, $context ),
					(int) $application_id
				);
			}
		);

		if ( ! $ok ) {
			return new \WP_Error( 'vakanssi_send_failed', __( 'The message could not be sent. Check your mail settings and try again.', 'vakanssi' ), array( 'status' => 500 ) );
		}

		return true;
	}

	/**
	 * The error to answer with when the Email module is switched off.
	 *
	 * Its own error code and its own sentence, because the generic
	 * `vakanssi_send_failed` message tells the reader to check their mail
	 * settings, and mail settings are not the problem: a feature is off. Names
	 * the screen that turns it back on rather than leaving them to find it.
	 *
	 * @return \WP_Error
	 */
	private static function sending_disabled_error() {
		return new \WP_Error(
			'vakanssi_email_disabled',
			__( 'Email & Notifications is switched off, so no message can be sent. Turn it back on under Hiring → Tools → Features.', 'vakanssi' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Whether a logged email can actually be rebuilt and resent.
	 *
	 * `wp_vakanssi_emails.template` is written by several producers and holds
	 * two different vocabularies: real {@see EmailTemplates} keys
	 * (`confirmation`, `reject`, `offer`, `recruiter_notification`) that can be
	 * re-rendered from the template settings, and bare LABELS for messages
	 * composed elsewhere — `custom` (an ad-hoc recruiter message),
	 * `interview_invite` / `interview_cancel` (Interviews), and labels other
	 * modules log. Only a subject is stored, never a body, so a label-only row
	 * has nothing to rebuild from unless its owner supplies a payload.
	 *
	 * The timeline uses this to decide whether to OFFER a Resend at all: the
	 * button used to appear on every logged email and then fail with a 409 on
	 * the label-only ones. A label-only row is offered only where its owner
	 * claims it. Interview invitations and cancellations are never offered here,
	 * whatever claims them: they are logged one row per attendee, so the row
	 * cannot say who to address, and the Interviews panel's own Resend invite
	 * replays the real message to the real attendee list instead.
	 *
	 * @param string $template       Logged template id or label.
	 * @param int    $application_id Application the row belongs to.
	 * @param string $subject        The subject logged on the row. A label-only
	 *                               row is identified by nothing else: several of
	 *                               a candidate's rows can share one label, and
	 *                               the log records no stage or interview to tell
	 *                               them apart, so a claimant answering per label
	 *                               answers the same way for all of them. Pass it
	 *                               whenever the row is in hand.
	 * @return bool
	 */
	public static function is_resendable( $template, $application_id = 0, $subject = '' ) {
		$template = (string) $template;

		if ( '' === $template ) {
			return false;
		}

		// With the Email module switched off nothing can be resent, so the button
		// must not be offered. Answered here rather than only in resend(): the
		// gate arrived with the module switch and the affordances did not, so the
		// timeline kept offering a Resend that could only fail, and failed with
		// "check your mail settings" for a site whose mail settings were fine.
		// Ahead of the filter, so a module claiming its own label cannot put the
		// button back while sending is off.
		if ( ! Mailer::sending_enabled() ) {
			return false;
		}

		// A label logged once per recipient names two audiences at once, so
		// {@see resend()} refuses it outright. Answer that here too, ahead of
		// the filter, so the timeline cannot offer a button that can only 409 —
		// the same contract the rest of this method keeps.
		if ( EmailTemplates::AUDIENCE_MIXED === EmailTemplates::audience( $template ) ) {
			return false;
		}

		if ( null !== ( new EmailTemplates() )->get( $template ) ) {
			return true;
		}

		/**
		 * Filters whether a non-template logged email can be rebuilt for a resend.
		 *
		 * The counterpart to `vakanssi/email/resend_payload`: whoever can supply
		 * a rebuilt payload should also claim it here, so the UI offers the button
		 * only where it will work. Answer for THIS row, not just the label — an
		 * automation email whose rule has since been deleted can no longer be
		 * rebuilt, and claiming the label wholesale would put the button back on a
		 * row that still 409s. `$subject` is what makes "this row" answerable at
		 * all when a candidate has several rows under one label. Internal seam,
		 * not part of the public v1 contract.
		 *
		 * @param bool   $resendable     Whether the message can be rebuilt.
		 * @param string $template       Logged template id or label.
		 * @param int    $application_id Application the row belongs to.
		 * @param string $subject        The subject logged on the row ('' when the
		 *                                caller did not have the row in hand).
		 */
		return (bool) apply_filters( 'vakanssi/email/resendable', false, $template, (int) $application_id, (string) $subject );
	}

	/**
	 * Where a resend of one logged email should actually go.
	 *
	 * ## Why the logged address is not the answer
	 *
	 * `vakanssi_emails.recipient` records where a message WENT, which stops
	 * being where it should go the moment somebody corrects the address. That
	 * is the ordinary case, not a corner one: a recruiter adding an application
	 * by hand mistypes the candidate's email, the confirmation and any
	 * follow-up go to a stranger, the recruiter notices and fixes the address on the
	 * profile, then presses Resend on the failed row in the Activity timeline.
	 * Resending to the logged address mails that stranger the candidate's name,
	 * the job they applied for, and, on some rows, a live single-use link
	 * that lets the holder act for the candidate. #279 fixed exactly this for the interview mail
	 * that Interviews sends itself; this is the generic resend path it left out,
	 * because a naive "always send to the candidate" breaks the second case
	 * below.
	 *
	 * ## The three answers
	 *
	 * - **Candidate** (the default, and everything unclassified): resolved LIVE
	 *   from the application's `candidate_id`. A blank stored address is not a
	 *   fallback to the logged one: blank is what GDPR erasure and the retention
	 *   purge leave behind, and resurrecting the logged address would mail an
	 *   erased candidate. Covers `confirmation`, `reject`, `offer`, `custom`,
	 *   `booking_link`, `automation`.
	 * - **Staff** ({@see EmailTemplates::audience()}'s allowlist): keeps the
	 *   logged address, which is the whole point of the affordance for
	 *   `recruiter_notification` and `booking_confirmed_organizer`. Nothing here
	 *   is the candidate's address, so a stale one leaks nothing to them; the
	 *   worst case is a staff message reaching a mailbox staff chose.
	 * - **Mixed**: refused. See {@see EmailTemplates::MIXED_AUDIENCE_LOG_LABELS}.
	 *
	 * The direction of the default is deliberate. An unclassified label treated
	 * as candidate-facing sends a staff message to the candidate's own address:
	 * wrong, immediately visible, and addressed to the person the application is
	 * about. Treated as staff-facing it sends a candidate's message to whatever
	 * address is on a row nobody has checked. Only one of those is a leak to a
	 * stranger.
	 *
	 * Public because the drawer timeline has to SHOW this answer before the
	 * recruiter commits to it. The confirmation used to ask "resend to the same
	 * recipient?" next to a label naming the logged address, while this method
	 * deliberately sent somewhere else. Both are now driven by this one
	 * resolver, so what the recruiter is asked and what happens cannot drift.
	 *
	 * @param string                    $template  Logged template id or label.
	 * @param array<string, mixed>      $email     Logged email row.
	 * @param array<string, mixed>|null $candidate Candidate record, or null.
	 * @return string|\WP_Error Recipient address, or the error to answer with.
	 */
	public function resend_recipient( $template, array $email, $candidate ) {
		$audience = EmailTemplates::audience( $template );

		if ( EmailTemplates::AUDIENCE_MIXED === $audience ) {
			return new \WP_Error(
				'vakanssi_ambiguous_recipient',
				__( 'Interview emails are logged once for each attendee, so this row cannot say who to resend it to. Use Resend invite on the interview instead.', 'vakanssi' ),
				array( 'status' => 409 )
			);
		}

		if ( EmailTemplates::AUDIENCE_STAFF === $audience ) {
			$recipient = (string) $email['recipient'];

			return is_email( $recipient )
				? $recipient
				: new \WP_Error( 'vakanssi_no_recipient', __( 'That email has no valid recipient to resend to.', 'vakanssi' ), array( 'status' => 400 ) );
		}

		$recipient = $candidate ? sanitize_email( (string) ( $candidate['email'] ?? '' ) ) : '';

		return is_email( $recipient )
			? $recipient
			: new \WP_Error(
				'vakanssi_no_recipient',
				__( 'This candidate has no email address on their profile, so there is nowhere to resend this.', 'vakanssi' ),
				array( 'status' => 400 )
			);
	}

	/**
	 * Resend a previously-logged email.
	 *
	 * A recruiter re-sending a bounced/failed or lost message. Sends immediately
	 * (an explicit action, not a deferred trigger), with freshly-rebuilt merge
	 * context from the current records, to the recipient
	 * {@see resend_recipient()} resolves for the logged row's audience.
	 * Bypasses both the template's automatic-send flag and the once-only dedup
	 * guard.
	 *
	 * A resend deliberately writes a NULL dedupe_key (multiple resends of the
	 * same email are allowed), so — unlike an automatic send — it is NOT
	 * protected by the UNIQUE dedupe_key index. Two recruiters clicking
	 * "Resend" on the same logged email at the same instant would otherwise
	 * both go through. A non-blocking MySQL named lock scoped to this email id
	 * serializes that: the first caller proceeds, a truly concurrent second
	 * caller gets an instant 409 instead of racing it. The lock is released as
	 * soon as this call returns, so a deliberate SEQUENTIAL re-resend is
	 * unaffected and still succeeds.
	 *
	 * Label-only rows (see {@see is_resendable()}) cannot be rebuilt and return
	 * a 409; the timeline no longer offers the button for them, but this stays
	 * as the authoritative check for a direct REST call.
	 *
	 * @param int $application_id Application the email belongs to.
	 * @param int $email_id       Logged email row id.
	 * @return true|\WP_Error
	 */
	public function resend( $application_id, $email_id ) {
		global $wpdb;

		// Checked before the lock: nothing here can succeed with the module off,
		// and the generic failure at the bottom of this method blamed the site's
		// mail settings for it.
		if ( ! Mailer::sending_enabled() ) {
			return self::sending_disabled_error();
		}

		$lock = vakanssi_lock_name( 'resend_' . (int) $email_id );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- MySQL named lock (GET_LOCK) so two requests cannot resend the same email at once; no WordPress API takes a named lock, and a lock result is never cached.
			return new \WP_Error( 'vakanssi_conflict', __( 'This email is already being resent.', 'vakanssi' ), array( 'status' => 409 ) );
		}

		try {
			$email = ( new EmailRepository() )->find( (int) $email_id );
			if ( ! $email || (int) $email['application_id'] !== (int) $application_id ) {
				return new \WP_Error( 'vakanssi_not_found', __( 'Email not found.', 'vakanssi' ), array( 'status' => 404 ) );
			}

			$application = $this->applications->find( (int) $application_id );
			if ( ! $application ) {
				return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
			}
			$candidate = ! empty( $application['candidate_id'] ) ? $this->candidates->find( (int) $application['candidate_id'] ) : null;

			// Read before the context build (moved up from below) so the REAL
			// logged template id/label is available to pass as $template_key.
			$template = (string) $email['template'];

			$recipient = $this->resend_recipient( $template, $email, $candidate );
			if ( is_wp_error( $recipient ) ) {
				return $recipient;
			}

			$context = $candidate
				? $this->context_from_records( $application, $candidate, (int) $application['stage_id'], (int) $application_id, $template )
				: $this->context_from_data( array( 'job_id' => (int) $application['job_id'] ), (int) $application_id, $template );

			// The recruiter-only values too, re-read from the records as they
			// stand today. Without them a resent team notification arrived with
			// the literal tokens `{candidate_email}`, `{candidate_phone}` and
			// `{source}` in the body and no Review application button. Safe to
			// add unconditionally because the RENDERER decides who may see them:
			// EmailTemplates::scrub_staff_tags() blanks the staff-only ones for
			// every template that is not in STAFF_TEMPLATES. This used to rely
			// instead on candidate templates never referencing them, which held
			// only until someone edited one under Settings → Emails.
			$context = self::staff_context( $template, $this->recruiter_context( $context, (int) $application_id ) );

			/**
			 * Filters a rebuilt subject/body for resending a logged email.
			 *
			 * Not every logged email came from a template in this module. A module
			 * that renders its own message logs it under a label that is not a
			 * template key, so a resend has nothing here to render from and must
			 * ask whoever owns that message to rebuild it. Return `array( 'subject' => string, 'body' => string )` to
			 * supply the payload, or null to fall through to the template path.
			 *
			 * `$subject` is the subject this row actually went out with, and it is
			 * the only thing distinguishing one label-only row from another on the
			 * same application: the log records no stage, no interview, nothing
			 * else a claimant could key on. A claimant that ignores it rebuilds
			 * the same message for every row it owns.
			 *
			 * @param array|null            $payload        Rebuilt payload, or null.
			 * @param string                $template       Logged template id or label.
			 * @param array<string, string> $context        Merge context.
			 * @param int                   $application_id Application id.
			 * @param string                $subject        Subject logged on the row.
			 */
			// Pinned around the FILTER, not just the send: whoever answers it
			// renders the message inside the callback, so the language has to be
			// right before they run, not after. The template branch below needs
			// no pin of its own; Mailer::send() renders inside one.
			$payload = Mailer::in_site_locale(
				static function () use ( $template, $context, $application_id, $email ) {
					return apply_filters( 'vakanssi/email/resend_payload', null, $template, $context, (int) $application_id, (string) $email['subject'] );
				}
			);

			// The printed parts, checked where they return: an array subject
			// falls back to the subject the row went out with, an array body
			// to none (so the template path below runs).
			if ( is_array( $payload ) ) {
				$payload = \Vakanssi\Support\FilteredString::each(
					'vakanssi/email/resend_payload',
					array_intersect_key( $payload, array_flip( array( 'subject', 'body' ) ) ),
					array(
						'subject' => (string) $email['subject'],
						'body'    => '',
					)
				);
			}

			if ( is_array( $payload ) && '' !== trim( (string) ( $payload['body'] ?? '' ) ) ) {
				$ok = $this->mailer->send_message(
					$recipient,
					(string) ( $payload['subject'] ?? '' ),
					(string) $payload['body'],
					(int) $application_id,
					$template
				);
			} else {
				$ok = $this->mailer->send( $template, $recipient, $context, (int) $application_id, true, true );

				// Nothing could rebuild this message. Say so plainly rather than
				// reporting a success the recipient never received.
				if ( ! $ok && null === ( new EmailTemplates() )->get( $template ) ) {
					return new \WP_Error(
						'vakanssi_not_resendable',
						__( 'This email cannot be resent because its content is no longer available to rebuild.', 'vakanssi' ),
						array( 'status' => 409 )
					);
				}
			}

			if ( ! $ok ) {
				return new \WP_Error( 'vakanssi_send_failed', __( 'The email could not be resent. Check your mail settings and try again.', 'vakanssi' ), array( 'status' => 500 ) );
			}

			return true;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the MySQL named lock taken above with GET_LOCK; no WordPress API releases a named lock.
		}
	}

	/**
	 * Record a candidate email as sent without sending anything.
	 *
	 * For sample content only ({@see \Vakanssi\Admin\SampleContent::seed()}):
	 * a sample application's email history should hold the messages a real one
	 * would have, but sample candidates have @example.com addresses and nothing
	 * may be mailed, so this never reaches wp_mail() and fires no `vakanssi/*`
	 * action. (The merge context runs the same filters a real send runs.)
	 *
	 * The row is the one {@see Mailer::send()} leaves after a successful send,
	 * so every reader of the log treats it as one: a real template key (never
	 * a label, see the `template` hazard in {@see is_resendable()}), the subject
	 * that template renders from the same merge context, in the site's
	 * language, the candidate's address, status `sent`, and the once-only
	 * dedupe key, so a later automatic send of the same template is not sent a
	 * second time. A Resend from the drawer then rebuilds the body from the
	 * template, exactly as for a real row.
	 *
	 * Only candidate-facing templates are accepted: a staff template's row would
	 * name a staff address this method has no business inventing.
	 *
	 * @param string $key            Template id: `confirmation`, `reject` or `offer`.
	 * @param int    $application_id Application id.
	 * @param string $at             When it was "sent", UTC `Y-m-d H:i:s`.
	 * @param int    $stage_id       The stage the real send would have named in
	 *                               `{stage}`: the destination of the move for a
	 *                               rejection or offer, 0 (no stage, as
	 *                               {@see on_created()} sends it) for a
	 *                               confirmation. Never the stage the application
	 *                               sits in now, which is later than the email.
	 * @return int The log row id, or 0 when nothing was recorded.
	 */
	public function log_sample_send( $key, $application_id, $at, $stage_id = 0 ) {
		$key = (string) $key;
		if ( ! Mailer::sending_enabled()
			|| null === ( new EmailTemplates() )->get( $key )
			|| EmailTemplates::AUDIENCE_CANDIDATE !== EmailTemplates::audience( $key )
			|| EmailTemplates::is_staff_template( $key ) ) {
			return 0;
		}

		$application = $this->applications->find( (int) $application_id );
		$candidate   = $application && ! empty( $application['candidate_id'] ) ? $this->candidates->find( (int) $application['candidate_id'] ) : null;
		$recipient   = $candidate ? sanitize_email( (string) ( $candidate['email'] ?? '' ) ) : '';
		if ( ! $application || ! is_email( $recipient ) ) {
			return 0;
		}

		$context   = $this->context_from_records( $application, $candidate, (int) $stage_id, (int) $application_id, $key );
		$templates = new EmailTemplates();
		$subject   = Mailer::in_site_locale(
			static function () use ( $templates, $key, $context ) {
				return $templates->subject( $key, $context );
			}
		);

		return ( new EmailRepository() )->insert_if_application_exists(
			array(
				'application_id' => (int) $application_id,
				'template'       => $key,
				'dedupe_key'     => Mailer::dedupe_key( $application_id, $key ),
				'recipient'      => $recipient,
				'subject'        => Mailer::plain_subject( (string) $subject ),
				'status'         => 'sent',
				'sent_at'        => (string) $at,
				'created_at'     => (string) $at,
			)
		);
	}

	/**
	 * Build merge context from raw submission data.
	 *
	 * @param array<string, mixed> $data           Submission data.
	 * @param int                  $application_id Application id, when known
	 *                                              (0 when not — e.g. capture
	 *                                              has not inserted a row yet).
	 * @param string               $template_key   The template this context is
	 *                                             being built for ('confirmation',
	 *                                             'reject', 'offer',
	 *                                             'recruiter_notification', or a
	 *                                             resend's logged template/label),
	 *                                             or '' when one build is shared
	 *                                             across more than one template.
	 * @return array<string, string>
	 */
	private function context_from_data( array $data, $application_id = 0, $template_key = '' ) {
		$first = isset( $data['first_name'] ) ? (string) $data['first_name'] : '';
		$last  = isset( $data['last_name'] ) ? (string) $data['last_name'] : '';
		$job   = isset( $data['job_id'] ) ? JobTitle::current( (int) $data['job_id'] ) : '';

		return $this->context( $first, $last, $job, '', (int) $application_id, (string) $template_key );
	}

	/**
	 * Build merge context from stored records.
	 *
	 * @param array<string, mixed> $application    Application row.
	 * @param array<string, mixed> $candidate      Candidate row.
	 * @param int                  $stage_id       Destination stage id.
	 * @param int                  $application_id Application id, when known.
	 * @param string               $template_key   The template this context is
	 *                                             being built for — see
	 *                                             {@see context_from_data()}.
	 * @return array<string, string>
	 */
	private function context_from_records( array $application, array $candidate, $stage_id, $application_id = 0, $template_key = '' ) {
		$job   = ! empty( $application['job_title'] ) ? $application['job_title'] : JobTitle::current( (int) $application['job_id'] );
		$stage = $this->stages->find( $stage_id );

		// The candidate's own contact details go in BEFORE the placeholders filter
		// runs, so a callback sees them and can override them, as it already can
		// in the other context builder. The Emails screen advertises both
		// tags for every template and this builder serves the Rejection and Offer
		// sends, so leaving them empty mailed the candidate a blank gap. They are
		// the recipient's own details (not STAFF_ONLY_TAGS), so any template may
		// use them.
		return $this->context(
			(string) $candidate['first_name'],
			(string) $candidate['last_name'],
			(string) $job,
			$stage ? (string) $stage['name'] : '',
			(int) $application_id,
			(string) $template_key,
			sanitize_email( (string) ( $candidate['email'] ?? '' ) ),
			(string) ( $candidate['phone'] ?? '' )
		);
	}

	/**
	 * Assemble the merge context.
	 *
	 * @param string $first          First name.
	 * @param string $last           Last name.
	 * @param string $job            Job title.
	 * @param string $stage          Stage name.
	 * @param int    $application_id Application id, when known — see
	 *                               {@see context_from_data()}.
	 * @param string $template_key   The template this context is being built
	 *                               for — see {@see context_from_data()}.
	 * @param string $email          The candidate's email, when the caller has the record.
	 * @param string $phone          The candidate's phone, when the caller has the record.
	 * @return array<string, string>
	 */
	private function context( $first, $last, $job, $stage, $application_id = 0, $template_key = '', $email = '', $phone = '' ) {
		$company = (string) vakanssi_setting( 'company_name', '' );
		if ( '' === $company ) {
			$company = get_bloginfo( 'name' );
		}
		$company = \Vakanssi\Support\FilteredString::of( 'vakanssi/email/company', apply_filters( 'vakanssi/email/company', $company ), $company );

		$context = array(
			'first_name'      => $first,
			'last_name'       => $last,
			'full_name'       => trim( $first . ' ' . $last ),
			'job_title'       => '' !== $job ? $job : __( 'the position', 'vakanssi' ),
			'company'         => $company,
			'stage'           => $stage,
			'site_name'       => get_bloginfo( 'name' ),
			// Every remaining tag the Emails settings screen advertises, declared
			// here; context_from_records() passes the candidate's contact details
			// in, and the staff paths fill all four in.
			//
			// A tag the context does not hold is not filled: a saved template
			// drops it, and an ad-hoc message (EmailTemplates::render_custom_*())
			// keeps it as typed, so an ad-hoc message using {application_url}
			// would mail the candidate "{application_url}". `scrub_staff_tags()`
			// can also only blank a key that EXISTS.
			//
			// Declaring them empty here closes that by construction rather than on
			// one path: an advertised tag always resolves to a value or to
			// nothing, and the two STAFF_ONLY_TAGS are still blanked for every
			// candidate-facing template by scrub_staff_tags(). recruiter_context()
			// overwrites all four for the staff paths that are allowed them.
			'candidate_email' => (string) $email,
			'candidate_phone' => (string) $phone,
			'source'          => '',
			'application_url' => '',
		);

		/**
		 * Filters the `vakanssi/email/placeholders` placeholder/merge-tag map
		 * before subject/body substitution. One filter name for every templated
		 * candidate email: this Email module (confirmation, reject, offer,
		 * recruiter_notification, custom, and resend sends) applies it, and so
		 * can any other sender of a templated candidate email. Return the (possibly
		 * modified) context array; a custom key added here substitutes in both
		 * subject and body wherever a built-in key does.
		 *
		 * Those four keys (`application_url`, `candidate_email`, `candidate_phone`,
		 * `source`) are always PRESENT in the context a callback receives, because
		 * every tag the settings screen advertises is declared above, but on the
		 * `on_created()` path they are still empty at this point, and on `resend()`
		 * `application_url` and `source` are, while `candidate_email` and
		 * `candidate_phone` already hold the candidate's real values when the
		 * application has a candidate record. Either way this filter runs BEFORE
		 * {@see recruiter_context()} fills the four in, so a value a callback sets
		 * for any of them on those two paths is silently overwritten by that later
		 * merge. On the stage-change and custom-message paths the two contact tags
		 * are real when the callback runs and its override stands.
		 *
		 * @since 0.32.0
		 *
		 * @param array<string, string> $context        Merge context (placeholder key => value).
		 * @param int                   $application_id Application id (0 when not yet
		 *                                               known, e.g. before capture inserts
		 *                                               the row).
		 * @param string                $template_key   The template this context is for:
		 *                                               `confirmation`/`reject`/`offer`/
		 *                                               `recruiter_notification`/`custom`/a
		 *                                               resent email's logged template or
		 *                                               label. '' when one context build is
		 *                                               shared across more than one template.
		 */
		// Checked where the values enter, so every reader of the context (the
		// merge, the header, the button) gets text; a value a callback broke
		// keeps the one it had before (FilteredString::each()).
		return \Vakanssi\Support\FilteredString::each( 'vakanssi/email/placeholders', apply_filters( 'vakanssi/email/placeholders', $context, (int) $application_id, (string) $template_key ), $context );
	}

	/**
	 * The recruiter notification recipient: a per-job override (when set and
	 * valid) takes precedence over the global setting, which falls back to the
	 * site admin email.
	 *
	 * @param int $job_id Job the application belongs to (0 when unknown).
	 * @return string
	 */
	private function notify_address( $job_id = 0 ) {
		$email = '';

		if ( $job_id ) {
			$job_email = (string) get_post_meta( (int) $job_id, JobFields::META_NOTIFY_EMAIL, true );
			if ( is_email( $job_email ) ) {
				$email = $job_email;
			}
		}

		if ( '' === $email ) {
			$settings = (array) get_option( EmailTemplates::OPTION, array() );
			$email    = ! empty( $settings['notify_email'] ) && is_email( $settings['notify_email'] ) ? $settings['notify_email'] : get_option( 'admin_email' );
		}

		/**
		 * Filter the recruiter-notification recipient.
		 *
		 * @param string $email  Resolved recipient.
		 * @param int    $job_id Job the application belongs to (0 when unknown).
		 */
		return (string) apply_filters( 'vakanssi/email/notify_address', $email, (int) $job_id );
	}
}
