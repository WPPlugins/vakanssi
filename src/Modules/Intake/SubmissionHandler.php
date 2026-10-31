<?php
/**
 * Application form submission handler.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake;

use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Modules\Email\EmailTemplates;
use Vakanssi\Modules\Email\Notifications;
use Vakanssi\Modules\Intake\Spam\SpamProviderResolver;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\SampleJobs;
use Vakanssi\Security\Sanitizer;
use Vakanssi\Support\EmailInput;
use Vakanssi\Support\UploadedFile;
use Vakanssi\Support\VisibleText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the public application POST (admin-post.php) using a robust
 * post-redirect-get flow: validate → spam-check → capture → redirect with a
 * success or error notice. Never trusts the request; all writes go through the
 * {@see CaptureService}.
 */
class SubmissionHandler {

	/**
	 * Hard cap on retained fields (and on entries within one array field), so a
	 * hostile POST cannot inflate the stored retry payload.
	 */
	const RETRY_MAX_FIELDS = 60;

	/**
	 * Hard cap, in characters, on one retained value of a field that has no
	 * limit of its own. A field with one ({@see CaptureService::max_length()},
	 * e.g. the 20,000-character cover letter) keeps up to that instead.
	 */
	const RETRY_MAX_LENGTH = 8000;

	/**
	 * Spam-check error codes that are not a bot signal.
	 *
	 * `vakanssi_captcha_missing`: the challenge was not completed, so no token
	 * was posted (a human can simply miss the box). `vakanssi_captcha_unavailable`:
	 * the provider could not be asked or could not answer, and fail_open (the
	 * setting, through the `vakanssi/antispam/fail_open` filter) did not let the
	 * submission through; nothing about the applicant was judged. Both keep the
	 * applicant's typing and cost no attempt, like a validation error. A token
	 * the provider rejected is {@see self::KEEP_TYPING_SPAM_ERRORS}. Every
	 * other spam-check error (honeypot, time-trap, rate limit, a third-party
	 * check's refusal) keeps nothing and counts.
	 */
	const RETRYABLE_SPAM_ERRORS = array( 'vakanssi_captcha_missing', 'vakanssi_captcha_unavailable' );

	/**
	 * Spam-check error codes that keep the applicant's typing.
	 *
	 * The retryable ones above, plus `vakanssi_captcha_failed`: a token the
	 * provider rejected. Real people get that too (a score-based check that
	 * scored them under the minimum, a Turnstile token that expired or was
	 * already spent), and
	 * wiping a whole application for it lost their work. It still COUNTS
	 * toward the per-IP attempt cap, unlike the retryable codes, so a bot
	 * posting forged tokens is throttled exactly as before. Keeping its typing
	 * gives it nothing it could not already get by posting no token at all,
	 * which keeps the typing and costs no attempt.
	 */
	const KEEP_TYPING_SPAM_ERRORS = array( 'vakanssi_captcha_missing', 'vakanssi_captcha_unavailable', 'vakanssi_captcha_failed' );

	/**
	 * @var SpamGuard
	 */
	private $spam;

	/**
	 * Names the active challenge provider's token field, which a retry never keeps.
	 *
	 * @var SpamProviderResolver
	 */
	private $challenge;

	/**
	 * @var CaptureService
	 */
	private $capture;

	/**
	 * @var ApplicationForm
	 */
	private $form;

	/**
	 * The named request fields, each through sanitize_textarea_field(), read
	 * once in handle(); what fail() hands back to the form.
	 *
	 * @var array<string, mixed>
	 */
	private $retained = array();

	/**
	 * Constructor.
	 *
	 * @param SpamGuard                 $spam      Spam guard.
	 * @param CaptureService            $capture   Capture service.
	 * @param ApplicationForm           $form      Form (for the shared notice key).
	 * @param SpamProviderResolver|null $challenge The resolver wired into the
	 *                                             spam check; a new one (which
	 *                                             reads the same settings) when
	 *                                             omitted.
	 */
	public function __construct( SpamGuard $spam, CaptureService $capture, ApplicationForm $form, ?SpamProviderResolver $challenge = null ) {
		$this->spam      = $spam;
		$this->capture   = $capture;
		$this->form      = $form;
		$this->challenge = $challenge ? $challenge : new SpamProviderResolver();
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_nopriv_vakanssi_apply', array( $this, 'handle' ) );
		add_action( 'admin_post_vakanssi_apply', array( $this, 'handle' ) );
		add_action( 'admin_init', array( $this, 'redirect_oversized' ) );
	}

	/**
	 * Send an application over PHP's post_max_size back to its job page.
	 *
	 * Over that limit PHP drops the whole body: $_POST and $_FILES arrive
	 * empty, so admin-post.php finds no `action`, runs no handler, and the
	 * applicant was left on a blank page. This runs on `admin_init`, which
	 * admin-post.php fires before it looks for an action, and only on that
	 * script. There is no nonce or job id to read, so the only lead is
	 * the referer, and it is trusted only as far as it names a published job
	 * on this site that takes applications. The redirect is rebuilt from that
	 * job and the message is a fixed string: nothing from the request is
	 * echoed. Anything else is left alone.
	 *
	 * @return void
	 */
	public function redirect_oversized() {
		if ( 'admin-post.php' !== ( isset( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '' ) ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		$length = isset( $_SERVER['CONTENT_LENGTH'] ) ? absint( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : 0;
		$limit  = (int) wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		if ( 'POST' !== $method || $limit <= 0 || $length <= $limit ) {
			return;
		}

		$job_id = self::job_from_referer( wp_get_referer() );
		if ( $job_id <= 0 ) {
			return;
		}

		set_transient(
			$this->form->notice_key(),
			sprintf(
				/* translators: %s: the size limit, e.g. "5 MB". */
				__( 'That file is larger than the %s limit.', 'vakanssi' ),
				size_format( ( new \Vakanssi\Security\ProtectedStorage() )->max_upload_size() )
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( add_query_arg( 'vakanssi_apply_error', '1', $this->return_url( $job_id ) ) . '#vakanssi-apply' );
		exit;
	}

	/**
	 * The open, published job a referer on this site points at, or 0.
	 *
	 * @param string|false $referer Referer, as wp_get_referer() returns it.
	 * @return int
	 */
	private static function job_from_referer( $referer ) {
		if ( ! is_string( $referer ) || '' === $referer || wp_parse_url( $referer, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return 0;
		}

		$job_id = url_to_postid( $referer );
		if ( ! $job_id || JobPostType::POST_TYPE !== get_post_type( $job_id ) ) {
			// Plain permalinks: /?vakanssi_job=<slug>. url_to_postid() drops the
			// query string, so it finds nothing, or the static front page.
			$query = array();
			wp_parse_str( (string) wp_parse_url( $referer, PHP_URL_QUERY ), $query );
			$slug   = isset( $query[ JobPostType::POST_TYPE ] ) && is_string( $query[ JobPostType::POST_TYPE ] ) ? sanitize_title( $query[ JobPostType::POST_TYPE ] ) : '';
			$post   = '' !== $slug ? get_page_by_path( $slug, OBJECT, JobPostType::POST_TYPE ) : null;
			$job_id = $post instanceof \WP_Post ? (int) $post->ID : 0;
		}

		if ( ! $job_id || JobPostType::POST_TYPE !== get_post_type( $job_id ) || 'publish' !== get_post_status( $job_id ) || null !== CaptureService::job_closed( $job_id ) ) {
			return 0;
		}

		return (int) $job_id;
	}

	/**
	 * Handle the submission.
	 *
	 * @return void
	 */
	public function handle() {
		$this->retained = array();
		$job_id         = isset( $_POST['job_id'] ) ? absint( wp_unslash( $_POST['job_id'] ) ) : 0;

		// Self-diagnostic probe (Settings → Status): a verified single-use marker
		// exercises the transport end-to-end, then exits before any counter,
		// nonce state, or persistence. See CompatibilityProbe. All it reports
		// back is whether its multipart POST arrived with the test file.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The marker is itself HMAC-signed, single-use and time-boxed; it is the probe's own credential and is verified inside consume_synthetic_marker().
		$marker = isset( $_POST[ SpamGuard::SYNTHETIC ] ) ? sanitize_text_field( wp_unslash( $_POST[ SpamGuard::SYNTHETIC ] ) ) : '';
		if ( '' !== $marker && $this->spam->consume_synthetic_marker( $marker ) ) {
			$this->finish_synthetic( $job_id, ! empty( $_FILES['vakanssi_cv']['name'] ) );
		}

		// Throttle abusive hits per IP, plus a site-wide burst backstop for
		// IP-rotating floods. The check runs before the nonce gate so a bad-nonce
		// flood is caught.
		//
		// What COUNTS toward the per-IP cap is deliberately narrow: a hard nonce
		// failure, a spam-guard rejection (honeypot / time-trap / rate limit, a
		// challenge token the provider rejected), and a completed submission. An
		// ordinary validation failure — a blank required field, a typo'd email,
		// a missed required answer, a challenge left uncompleted or one that
		// could not be checked — does NOT count. It used to: note_attempt() ran
		// here, before validation, so ~21 corrections locked the applicant out
		// for an hour, and because the cap is
		// per source IP that lockout was shared by everyone behind a corporate
		// NAT. Fumbling an application form is not abuse. A request that reaches
		// validation has already cleared the honeypot, the signed time-trap, and a
		// valid job id, and it stores nothing when it fails.
		if ( $this->spam->is_attempt_flooded() ) {
			$this->fail( $job_id, __( 'Too many attempts from your network. Please try again later.', 'vakanssi' ), false );
		}

		if ( $this->spam->is_burst_exceeded() ) {
			$this->fail( $job_id, __( 'We are receiving an unusually high number of applications right now. Please try again shortly.', 'vakanssi' ), false );
		}

		$nonce       = isset( $_POST['vakanssi_apply_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['vakanssi_apply_nonce'] ) ) : '';
		$nonce_valid = wp_verify_nonce( $nonce, 'vakanssi_apply_' . $job_id );
		$nonce_ok    = $job_id && $nonce_valid;

		// Above this point the handler has read only the job id, the probe
		// marker (and, on the probe path, whether a CV file name arrived) and
		// the nonce. Every other request field it uses is read below, in this
		// method. That does not make the nonce binding: for a logged-out
		// applicant it is advisory (see the gate below), so their fields are
		// read, and judged by the other gates, whether or not it verified.
		//
		// Some fields are read more than once below. The named fields in
		// posted_field_names() (which include the active challenge provider's
		// token field) are read twice: through sanitize_text_field() for the
		// spam check, which leaves the values this plugin reads untouched (a
		// text honeypot, a `digits.hex` HMAC and a provider token), and through
		// sanitize_textarea_field(), which keeps a cover letter's line breaks,
		// for fail() to hand back to the form (minus the anti-spam fields and
		// the challenge token, see retry_fields()). Read before the nonce gate
		// because a logged-in applicant it refuses still gets their typing
		// back. The email is read through two sanitisers for
		// EmailInput::agreed_or_blank(), `consent` for the stored flag and for
		// the consent check, and the CV's file name for the missing-file check
		// and for the upload itself.
		$request = array();
		foreach ( self::posted_field_names( $job_id ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$request[ $key ]        = map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_text_field' );
				$this->retained[ $key ] = map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_textarea_field' );
			}
		}

		// The nonce is advisory for a logged-out applicant. Their nonce is
		// minted for user 0, so it is not tied to a session and adds no real
		// CSRF protection on a public apply action, and job pages are often
		// served from a page cache, which hands out nonces that have since
		// expired. A logged-out submission with a bad nonce therefore carries
		// on to the gates that do decide it: the signed time-trap, the
		// honeypot, the throttles and the captcha (all of which work behind a
		// page cache). Logged-in applicants bypass page caches and always carry
		// a fresh nonce, so for them a bad nonce is a hard refusal. A valid
		// job_id is required in every case.
		$require_nonce = (bool) apply_filters( 'vakanssi/intake/require_apply_nonce', is_user_logged_in(), $job_id );
		if ( ! $job_id || ( ! $nonce_ok && $require_nonce ) ) {
			// A hard nonce failure is an abuse signal (forged/replayed POST), so it
			// counts — but a logged-in recruiter whose session simply expired still
			// gets their typing back.
			$this->spam->note_attempt();
			$this->fail( $job_id, __( 'Your session expired. Please reload the page and try again.', 'vakanssi' ) );
		}

		// Spam checks (honeypot / time-trap / rate limit, then the challenge
		// provider and any other `vakanssi/intake/spam_check` callback).
		//
		// A challenge the applicant did not complete, or one that could not be
		// checked and that fail_open did not let through, is handled like a
		// validation error:
		// the typing is kept and no attempt is counted (see
		// RETRYABLE_SPAM_ERRORS). It used to share the honeypot's path, so a
		// missed box cleared the whole form and was a strike against the IP.
		// A token the provider rejected keeps the typing too, but counts (see
		// KEEP_TYPING_SPAM_ERRORS).
		$clean = $this->spam->check( $request );
		if ( is_wp_error( $clean ) ) {
			// Every code, not just the first: a later spam_check callback that
			// add()s its own refusal to the challenge's error is still counted,
			// and so is an empty WP_Error, which names no reason at all.
			$codes       = $clean->get_error_codes();
			$free        = array() !== $codes && array() === array_diff( $codes, self::RETRYABLE_SPAM_ERRORS );
			$keep_typing = array() !== $codes && array() === array_diff( $codes, self::KEEP_TYPING_SPAM_ERRORS );
			if ( ! $free ) {
				$this->spam->note_attempt();
			}
			$this->fail( $job_id, $clean->get_error_message(), $keep_typing );
		}

		// Required-field validation.
		//
		// The email is read twice, through each of WordPress's two sanitisers,
		// and kept only when they agree. sanitize_email() strips the bytes it
		// does not like BEFORE validating, so a mangled unicode address (e.g.
		// 'daña@example.com') would otherwise turn into a different, valid one
		// the applicant never typed; EmailInput::agreed_or_blank() returns null
		// for it instead, as for line breaks and `%xx` sequences. A field
		// posted as a list counts as blank. Null and blank both get the "valid
		// email address" message below.
		$email = '';
		if ( isset( $_POST['email'] ) && is_string( $_POST['email'] ) ) {
			$email = EmailInput::agreed_or_blank( sanitize_text_field( wp_unslash( $_POST['email'] ) ), sanitize_email( wp_unslash( $_POST['email'] ) ) );
		}

		// Sanitized submission data, built here (before validation, not after)
		// so the vakanssi/intake/validate seam below can run in the SAME phase
		// as the built-in required-field checks — i.e. before the spam counters
		// increment further down. Building this has no side effects (pure
		// sanitization), so doing it before we know the submission is valid is
		// free; it's also reused unchanged for capture() once validation passes.
		$data = array(
			'job_id'               => $job_id,
			'first_name'           => isset( $_POST['first_name'] ) ? Sanitizer::without_null_bytes( sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) ) : '',
			'last_name'            => isset( $_POST['last_name'] ) ? Sanitizer::without_null_bytes( sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) ) : '',
			'email'                => (string) $email,
			'phone'                => isset( $_POST['phone'] ) ? Sanitizer::without_null_bytes( sanitize_text_field( wp_unslash( $_POST['phone'] ) ) ) : '',
			'linkedin_url'         => isset( $_POST['linkedin_url'] ) && is_string( $_POST['linkedin_url'] ) ? esc_url_raw( wp_unslash( $_POST['linkedin_url'] ) ) : '',
			'cover_letter'         => isset( $_POST['cover_letter'] ) ? Sanitizer::without_null_bytes( sanitize_textarea_field( wp_unslash( $_POST['cover_letter'] ) ) ) : '',
			'applicant_country'    => isset( $_POST['applicant_country'] ) ? Sanitizer::without_null_bytes( sanitize_text_field( wp_unslash( $_POST['applicant_country'] ) ) ) : '',
			'consent'              => ! empty( $_POST['consent'] ),
			'consent_basis'        => 'consent',
			'source'               => 'native',
			'referrer'             => wp_get_referer() ? wp_get_referer() : '',
			// Public re-application: if this person already has a live
			// application for this job, keep the CV they just attached instead
			// of discarding it. Set here rather than inside capture() because
			// it is a property of THIS entry point — the admin "Add
			// application" screen shares capture() and deliberately does not
			// opt in, since a member of staff is present to resolve a duplicate
			// rather than being told "thank you" and left to assume.
			'attach_cv_on_reapply' => true,
		);

		// A null email is one the two sanitisers disagreed about (see above):
		// the applicant never typed the address sanitisation would produce.
		// A name with no visible character (a no-break or zero-width space)
		// is a blank name: trim() strips ASCII whitespace only.
		if ( ! VisibleText::has_visible( $data['first_name'] ) || ! VisibleText::has_visible( $data['last_name'] ) || null === $email || '' === $email ) {
			$this->fail( $job_id, __( 'Please provide your name and a valid email address.', 'vakanssi' ) );
		}

		if ( apply_filters( 'vakanssi/intake/require_consent', true ) && empty( $_POST['consent'] ) ) {
			$this->fail( $job_id, __( 'Please confirm your consent to continue.', 'vakanssi' ) );
		}

		if ( empty( $_FILES['vakanssi_cv']['name'] ) ) {
			$this->fail( $job_id, __( 'Please attach your CV (PDF or Word document).', 'vakanssi' ) );
		}

		// Is this listing even open? First of the gates hoisted out of capture()
		// into the validation phase — i.e. ahead of the counters below. There is
		// no point asking someone to fix an answer on a job that closed while
		// their form sat open, and a POST here is never an abuse signal: it
		// stores nothing. Running it after the counters meant every such POST
		// consumed one of the five submissions that IP gets per hour AND a slot
		// on the site-wide burst backstop, so a crafted stream of POSTs at one
		// closed listing could lock real applicants out of every OTHER open job.
		// capture() still enforces this as the authoritative gate.
		$closed = CaptureService::job_closed( $job_id );
		if ( $closed ) {
			// Keep nothing. "Your answers have been kept below" needs a form
			// below, and no page shows one for a job job_closed() refuses: a
			// missing, unpublished or password-locked job sends the visitor to
			// the home page, and the job page itself prints no form once the
			// closing date has passed, for an external apply URL, or with the
			// native form switched off (JobEligibility::apply_state() and
			// ApplicationForm::render() hide the form on the same closing date,
			// apply URL and intake switch). This used to ask job_is_public(),
			// which ignores all three, so an expired job promised answers below
			// an empty page and stored them for nothing. fail() applies the same
			// rule to every earlier gate.
			$this->fail( $job_id, $closed->get_error_message(), false );
		}

		/**
		 * Filter the sanitized submission data before it is validated, captured,
		 * or announced on `vakanssi/application/created`.
		 *
		 * This is where a module that collects its own fields on the apply form
		 * puts them, so the rest of the pipeline reads one resolved value instead
		 * of each consumer reaching back into `$_POST` for itself. Before it
		 * existed, each consumer of such a field (its validation, a stored
		 * snapshot, a rule that reads the answer) parsed the superglobal again, and no path that is not a browser POST could
		 * supply answers at all.
		 *
		 * Runs BEFORE `vakanssi/intake/validate` deliberately, so a validator can
		 * read what was attached rather than re-deriving it, and before the spam
		 * counters, so a rejected submission costs no quota. It therefore also
		 * runs for submissions that are about to fail: keep callbacks pure and
		 * cheap, and do not write anything here.
		 *
		 * `CaptureService` reads named keys only and never iterates this array,
		 * so an added key is inert for storage and simply travels through to the
		 * `vakanssi/application/created` payload.
		 *
		 * @since 0.34.1
		 *
		 * @param array<string, mixed> $data   Sanitized submission data.
		 * @param int                  $job_id Job id.
		 */
		$data = (array) apply_filters( 'vakanssi/intake/data', $data, $job_id );

		/**
		 * Extra required-field validation, e.g. an add-on's own required
		 * questions. Inert until something hooks it. Runs in the same
		 * validation phase as the built-in required-field checks just above —
		 * i.e. before the spam counters increment below — so a submission
		 * rejected only by this seam doesn't count against flood/burst limits,
		 * matching how the built-in checks already behave. Non-empty means the
		 * submission is rejected the same way: this handler has no accumulated
		 * $errors array — every failure short-circuits via fail(), which stores
		 * one notice and redirects back to the form.
		 *
		 * @param array  $errors Error strings collected so far (empty by default).
		 * @param array  $data   Sanitized submission data.
		 * @param int    $job_id Job id.
		 */
		$extra_errors = (array) apply_filters( 'vakanssi/intake/validate', array(), $data, $job_id );
		if ( ! empty( $extra_errors ) ) {
			$this->fail( $job_id, implode( ' ', array_map( 'strval', $extra_errors ) ) );
		}

		// Field lengths, the third gate hoisted out of capture(). A letter
		// pasted past the cap is an applicant's mistake like any other
		// validation error, but it was only caught inside capture(), after
		// the counters, so four over-long letters and one real application
		// used up the IP's five submissions for the hour. Judged on the same
		// filtered $data capture() would store; capture() still checks it.
		//
		// It is bounded like every other validation failure: it stores
		// nothing but one retry payload, at most
		// ApplicationForm::retry_storage_limit() of them per IP per window,
		// each kept for 15 minutes and never larger than the request that
		// produced it (post_max_size), with each kept value capped in
		// retry_fields().
		$too_long = CaptureService::over_length( $data );
		if ( $too_long ) {
			$this->fail( $job_id, $this->applicant_message( $too_long, $job_id ) );
		}

		// The CV's $_FILES leaves, read here like every other field and
		// normalised by UploadedFile; the storage layer validates the file
		// fully. A field posted as a list (`vakanssi_cv[]`) has no single name
		// and normalises to null: it is not one CV, so ask for one.
		$cv = UploadedFile::normalise(
			array(
				'name'     => isset( $_FILES['vakanssi_cv']['name'] ) && is_string( $_FILES['vakanssi_cv']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['vakanssi_cv']['name'] ) ) : null,
				'type'     => isset( $_FILES['vakanssi_cv']['type'] ) ? sanitize_text_field( wp_unslash( $_FILES['vakanssi_cv']['type'] ) ) : '',
				'tmp_name' => isset( $_FILES['vakanssi_cv']['tmp_name'] ) && is_string( $_FILES['vakanssi_cv']['tmp_name'] ) ? sanitize_text_field( $_FILES['vakanssi_cv']['tmp_name'] ) : '',
				'error'    => isset( $_FILES['vakanssi_cv']['error'] ) ? (int) $_FILES['vakanssi_cv']['error'] : UPLOAD_ERR_NO_FILE,
				'size'     => isset( $_FILES['vakanssi_cv']['size'] ) ? (int) $_FILES['vakanssi_cv']['size'] : 0,
			)
		);
		if ( null === $cv ) {
			$this->fail( $job_id, __( 'Please attach your CV (PDF or Word document).', 'vakanssi' ) );
		}

		// The second hoisted gate: is the CV actually a document we accept?
		// Attaching a JPEG or a 40 MB file is an ordinary applicant mistake, and
		// like every other validation failure here it stores nothing — but it
		// only used to be caught inside capture(), after the counters, so on a
		// shared office NAT one person picking the wrong file spent a slot of
		// the whole network's hourly quota. Runs LAST of the field checks so the
		// applicant hears about what they typed (including extra fields,
		// above) before what they attached; capture() re-validates on the way to
		// storage regardless.
		$bad_file = $this->capture->invalid_upload( $cv );
		if ( $bad_file ) {
			$this->fail( $job_id, $bad_file->get_error_message() );
		}

		// Past every gate: this is a real submission, so it counts.
		//
		// The rate limit is enforced HERE, on the count this submission just
		// produced, not only on the earlier is_rate_limited() read. That read
		// happens before validation (so a fumbled form never counts), which
		// leaves a window where a simultaneous burst all sees the same
		// under-limit value and sails through together. The counter increments
		// atomically, so the request that pushes it past the limit knows it did
		// and stops before anything is stored.
		$this->spam->note_attempt();
		if ( $this->spam->over_limit( $this->spam->record() ) ) {
			$this->fail( $job_id, __( 'Too many submissions. Please try again later.', 'vakanssi' ), false );
		}
		$this->spam->note_submission();

		$result = $this->capture->capture( $data, $cv );

		if ( is_wp_error( $result ) ) {
			$this->fail( $job_id, $this->applicant_message( $result, $job_id ) );
		}

		$this->succeed( $job_id, (int) $result );
	}

	/**
	 * What the applicant is told about a failed capture.
	 *
	 * Every error shows its own message except a storage failure (the folder is
	 * missing, unwritable or misconfigured, or the uploader failed the move):
	 * that one is the site owner's to fix, and its wording names a server
	 * folder. The applicant gets one plain sentence; the technical detail stays
	 * in Site Health and the admin notice. Their typed answers are kept either
	 * way ({@see fail()}).
	 *
	 * A source that is too long is the other exception. The applicant never
	 * types one: this form sets `native`, so only a `vakanssi/intake/data`
	 * filter can make it too long, and the staff sentence naming the source
	 * would ask the applicant to fix what they cannot. They get the generic
	 * sentence, and the site owner gets a line in the PHP error log naming the
	 * job (no applicant data), as an anti-spam provider fault is logged. A
	 * phone number that is too long keeps its own message: the applicant
	 * typed it and can shorten it.
	 *
	 * @param \WP_Error $error  The error {@see CaptureService::capture()} or
	 *                          {@see CaptureService::over_length()} returned.
	 * @param int       $job_id Job applied to.
	 * @return string
	 */
	private function applicant_message( \WP_Error $error, $job_id ) {
		if ( array() !== array_intersect( array( 'vakanssi_storage', 'vakanssi_move' ), $error->get_error_codes() ) ) {
			return __( "We couldn't receive your CV right now. Please try again later.", 'vakanssi' );
		}

		$data = $error->get_error_data();
		if ( 'vakanssi_field_too_long' === $error->get_error_code() && is_array( $data ) && 'source' === ( $data['field'] ?? '' ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the site owner's only signal that a filter on their site blocks every application; there is no dedicated logger, and the line carries no applicant data.
			error_log( sprintf( 'vakanssi: an application to job %1$d was not saved: a vakanssi/intake/data filter set a source longer than %2$d characters.', (int) $job_id, CandidateRepository::REFUSED_LENGTHS['source'] ) );

			return __( 'We could not save your application. Please try again.', 'vakanssi' );
		}

		return $error->get_error_message();
	}

	/**
	 * Redirect back on success.
	 *
	 * @param int $job_id         Job id.
	 * @param int $application_id Newly created (or re-used, on an idempotent
	 *                            re-apply) application id.
	 * @return void
	 */
	private function succeed( $job_id, $application_id ) {
		$args = array( 'vakanssi_applied' => '1' );

		// The confirmation panel says a confirmation email is coming only when
		// this submission queued one that will actually send. A re-apply to the
		// same role returns the existing application without firing `created`,
		// and `vakanssi/email/notify_applicant` can suppress the send, so the
		// template switch alone would promise mail that never leaves.
		if ( Notifications::confirmation_queued( $application_id ) && ( new EmailTemplates() )->is_enabled( 'confirmation' ) ) {
			$args['vakanssi_emailed'] = '1';
		}

		$url = add_query_arg( $args, $this->return_url( $job_id ) ) . '#vakanssi-apply';

		/**
		 * Filters the URL an applicant is redirected to after a successful
		 * submission.
		 *
		 * The result still goes through `wp_safe_redirect()`: that function only
		 * allows the site's own host by default, so a filtered URL pointing at a
		 * different host (e.g. a hosted "thank you" page) would otherwise be
		 * silently downgraded to the site's home URL. To let a same- or
		 * cross-host URL survive, the filtered URL's host is added to
		 * `allowed_redirect_hosts` for this single redirect only (added
		 * immediately before, removed immediately after) — no global
		 * registration required. A URL that still fails `wp_safe_redirect()`'s
		 * own validation (e.g. not http/https) falls back to the site's home
		 * URL, exactly as it would with no callback attached.
		 *
		 * @since 0.32.0
		 *
		 * @param string $url            Default success URL: the job's return
		 *                                URL with `vakanssi_applied=1` (plus
		 *                                `vakanssi_emailed=1` when a confirmation
		 *                                email was queued) and the
		 *                                `#vakanssi-apply` fragment.
		 * @param int    $job_id         Job id.
		 * @param int    $application_id Newly created (or re-used) application id.
		 */
		$url = (string) apply_filters( 'vakanssi/intake/success_url', $url, $job_id, $application_id );

		$host       = (string) wp_parse_url( $url, PHP_URL_HOST );
		$allow_host = static function ( $hosts ) use ( $host ) {
			return '' !== $host ? array_merge( $hosts, array( $host ) ) : $hosts;
		};

		add_filter( 'allowed_redirect_hosts', $allow_host );
		wp_safe_redirect( $url );
		remove_filter( 'allowed_redirect_hosts', $allow_host );
		exit;
	}

	/**
	 * Terminate a synthetic probe request with a diagnostic redirect.
	 *
	 * @param int  $job_id   Job post ID from the probe payload.
	 * @param bool $has_file Whether the probe's POST arrived with a file name
	 *                       in `$_FILES['vakanssi_cv']` (read by handle()).
	 * @return void
	 */
	private function finish_synthetic( $job_id, $has_file ) {
		$status = 'ok';
		if ( ! $job_id || JobPostType::POST_TYPE !== get_post_type( $job_id ) ) {
			$status = 'bad_job';
		} elseif ( ! $has_file ) {
			$status = 'no_file';
		} elseif ( ! ( new \Vakanssi\Security\ProtectedStorage() )->accepts_writes() ) {
			// The probe's PDF only proves the multipart POST survived the
			// server ($_FILES arrived) — it never touches storage, because a
			// synthetic submission must persist nothing. Without this check
			// the probe reported "pass" on sites where every real CV upload
			// failed on an uncreatable or read-only storage directory.
			$status = 'storage_unwritable';
		}
		wp_safe_redirect( add_query_arg( 'vakanssi_synth', $status, $this->return_url( $job_id ) ) );
		exit;
	}

	/**
	 * Store an error notice (plus, normally, what the applicant typed) and
	 * redirect back to the form.
	 *
	 * Post-redirect-get means the browser never re-posts, so without this the
	 * applicant landed on a completely blank form and had to retype everything —
	 * name, cover letter, LinkedIn, country and every extra-field answer — over one
	 * missed field. The retained values ride a single-use random token in the
	 * URL rather than anything keyed to the visitor, which keeps the flow safe
	 * behind a page cache and stops two applicants on one NAT from reading each
	 * other's error.
	 *
	 * @param int    $job_id  Job id.
	 * @param string $message Error message.
	 * @param bool   $retry   Whether to retain the submitted values. False for
	 *                        flood/spam rejections — we want those to stop, and
	 *                        their payload is not worth storing. Overruled for a
	 *                        job that takes no applications (see below).
	 * @return void
	 */
	private function fail( $job_id, $message, $retry = true ) {
		$args = array( 'vakanssi_apply_error' => '1' );

		// Never keep answers for a job CaptureService::job_closed() refuses,
		// whichever gate failed first. "Your answers have been kept below"
		// needs a form below, and no page shows one for such a job: a
		// missing, unpublished or password-locked job (or no job id at all)
		// sends the visitor to the home page, and the job page prints no form
		// once the closing date has passed, for an external apply URL, or with
		// the native form switched off. Asked here rather than at each gate
		// because most gates (a blank name, consent, a missing CV, the nonce,
		// a missed challenge) run before handle() reaches its own job_closed()
		// check, and each of them used to store the applicant's data for a
		// form nobody would see.
		if ( $retry && null !== CaptureService::job_closed( $job_id ) ) {
			$retry = false;
		}

		// The MESSAGE also goes to the legacy per-IP transient, so it still
		// reaches the form if the token is lost in transit (an aggressive cache or
		// proxy stripping unknown query args). Only the message — never the
		// applicant's values, which travel by token alone.
		set_transient( $this->form->notice_key(), $message, MINUTE_IN_SECONDS );

		$token = $retry
			? $this->form->store_retry( $message, $this->retry_fields() )
			: '';
		if ( '' !== $token ) {
			$args['vakanssi_retry'] = $token;
		}

		wp_safe_redirect( add_query_arg( $args, $this->return_url( $job_id ) ) . '#vakanssi-apply' );
		exit;
	}

	/**
	 * The request fields passed to the spam check and, minus the anti-spam
	 * fields ({@see retry_fields()}), kept for the retry.
	 *
	 * The applicant fields the form prints and the anti-spam fields. Anything
	 * else (an extension's extra field, a challenge provider's token field) is
	 * added through the `vakanssi/intake/posted_fields` filter; a field that is
	 * not named here is left out of both. The handler reads a few control
	 * fields separately by name: `job_id`, the nonce, the compatibility-test
	 * marker, and the referer through `wp_get_referer()`; the CV comes from
	 * `$_FILES`.
	 *
	 * @param int $job_id Job the application is for.
	 * @return string[]
	 */
	public static function posted_field_names( $job_id ) {
		$names = array(
			'first_name',
			'last_name',
			'email',
			'phone',
			'linkedin_url',
			'cover_letter',
			'applicant_country',
			'consent',
			SpamGuard::HONEYPOT,
			SpamGuard::TIMESTAMP,
		);

		/**
		 * Filter the request field names the apply handler reads.
		 *
		 * Add the name of any field your extension prints through
		 * `vakanssi/intake/form_fields`, or reads in `vakanssi/intake/spam_check`,
		 * so it is passed to the spam check and kept when the form is shown
		 * again after an error that keeps the typing. The honeypot, the time-trap
		 * token and the active challenge provider's token field, as its
		 * `request_field()` names it, are never kept.
		 *
		 * @param string[] $names  Field names.
		 * @param int      $job_id Job id.
		 */
		$names = (array) apply_filters( 'vakanssi/intake/posted_fields', $names, (int) $job_id );

		return array_values(
			array_unique(
				array_filter(
					$names,
					static function ( $name ) {
						return is_string( $name ) && '' !== $name;
					}
				)
			)
		);
	}

	/**
	 * The submitted values worth handing back to the form, sanitised.
	 *
	 * The named fields from {@see posted_field_names()} minus the anti-spam
	 * ones: the honeypot, the time-trap token and the active challenge
	 * provider's token field ({@see SpamProviderResolver::token_field()}).
	 * The challenge token used to be kept, so every retry stored it in the
	 * retry transient next to the applicant's answers. Bounded in every direction
	 * so a hostile POST cannot inflate the stored payload.
	 *
	 * File inputs are absent by nature — a browser will not let us refill one —
	 * which is why the form tells the applicant to re-attach their CV.
	 *
	 * Built from {@see $retained}, which handle() reads from the request once.
	 *
	 * @return array<string, mixed>
	 */
	private function retry_fields() {
		$skip = array( SpamGuard::HONEYPOT, SpamGuard::TIMESTAMP, $this->challenge->token_field() );

		$fields = array();
		foreach ( $this->retained as $key => $value ) {
			if ( count( $fields ) >= self::RETRY_MAX_FIELDS ) {
				break;
			}
			if ( in_array( $key, $skip, true ) ) {
				continue;
			}
			// Up to the field's own accepted maximum, so a letter the form
			// accepts comes back whole (a flat 8,000 used to cut the 20,000-
			// character cover letter), and never below the generic cap, so a
			// name refused as too long comes back for the applicant to shorten
			// rather than silently trimmed to fit.
			$limit = max( self::RETRY_MAX_LENGTH, CaptureService::max_length( (string) $key ) );
			$clean = $this->clean_retry_value( $value, 0, $limit );
			if ( null !== $clean ) {
				$fields[ sanitize_key( $key ) === $key ? $key : sanitize_text_field( $key ) ] = $clean;
			}
		}

		return $fields;
	}

	/**
	 * Sanitise one retained value, recursing at most one level into arrays
	 * (an extra field posts `name[question_id]`).
	 *
	 * @param mixed $value Raw value.
	 * @param int   $depth Current recursion depth.
	 * @param int   $limit Most characters one string keeps.
	 * @return string|array<string, string>|null Null when the value is unusable.
	 */
	private function clean_retry_value( $value, $depth, $limit = self::RETRY_MAX_LENGTH ) {
		if ( is_array( $value ) ) {
			// Two levels, because a checkbox group posts `field[qid][]` —
			// that is $_POST['field']['qid'] = array( 'PHP', 'Rust' ), one
			// level deeper than a text answer. Stopping at one silently dropped
			// every multi-choice selection from the retry, so the form told the
			// applicant their answers had been kept and then cleared the boxes.
			// Nothing deeper than a list of scalars is retained: the payload is
			// attacker-controlled, and the per-level count cap below still
			// applies at every level, so this cannot become an inflation vector.
			if ( $depth >= 2 ) {
				return null;
			}
			$out = array();
			foreach ( $value as $k => $v ) {
				if ( count( $out ) >= self::RETRY_MAX_FIELDS ) {
					break;
				}
				$clean = $this->clean_retry_value( $v, $depth + 1, $limit );
				if ( null !== $clean ) {
					$out[ sanitize_text_field( (string) $k ) ] = $clean;
				}
			}

			return $out;
		}

		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}

		// Characters, not bytes. substr() counted bytes, so a Hebrew letter
		// came back at 4,000 characters, and when the cut fell inside a
		// character (one leading ASCII letter before the Hebrew is enough)
		// the sanitiser discarded the whole, now invalid, string and the
		// letter came back empty. A CRLF line break becomes LF first, so it
		// counts once, the way the browser's maxlength and
		// CaptureService::char_length() count it.
		$value = str_replace( "\r\n", "\n", $value );
		$value = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, (int) $limit, 'UTF-8' ) : substr( $value, 0, (int) $limit );

		return Sanitizer::without_null_bytes( sanitize_textarea_field( $value ) );
	}

	/**
	 * Whether this visitor can view the job's own page: a published job that
	 * is not password-locked for them.
	 *
	 * Says nothing about whether that page shows the apply form: an expired
	 * job, one that takes applications on another site, or one with the
	 * native form switched off is public and shows no form. Whether answers
	 * can be kept is {@see fail()}'s question, and it asks
	 * {@see CaptureService::job_closed()} instead.
	 *
	 * @param int $job_id Job id.
	 * @return bool
	 */
	private function job_is_public( $job_id ) {
		$post = $job_id ? get_post( $job_id ) : null;

		return $post instanceof \WP_Post
			&& JobPostType::POST_TYPE === $post->post_type
			&& 'publish' === $post->post_status
			&& ! SampleJobs::is_sample( $post )
			&& ! post_password_required( $post );
	}

	/**
	 * Resolve a safe return URL for the job.
	 *
	 * @param int $job_id Job id.
	 * @return string
	 */
	private function return_url( $job_id ) {
		// Only a public job page renders the apply form, which is where the
		// notice is printed. A draft, private, trashed, or password-protected
		// permalink is a 404 or a password form, so the candidate never sees
		// why the application was refused. Those land on the home page, and
		// ApplicationForm prints the same notice there.
		if ( $this->job_is_public( $job_id ) ) {
			$url = get_permalink( $job_id );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}

		return home_url( '/' );
	}
}
