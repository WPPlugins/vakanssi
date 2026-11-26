<?php
/**
 * Application capture service.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake;

use Vakanssi\Audit\AuditLogger;
use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Modules\Jobs\JobEligibility;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\SampleJobs;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Security\Sanitizer;
use Vakanssi\Support\EmailIdentity;
use Vakanssi\Support\Iso;
use Vakanssi\Support\Transaction;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a validated application submission into persisted records.
 *
 * Owns the transactional shape of a capture: deduplicate the candidate, write the
 * application (with a job-title snapshot, consent, and a retention deadline),
 * store the CV in protected storage, record custom fields, audit, and fire the
 * extension hook. CV validation runs BEFORE any database write, so a rejected
 * upload never leaves an orphaned application behind; the database writes then run
 * in a single transaction, and any failure rolls them back AND deletes the stored
 * CV bytes (see {@see fail()}) so no untracked file or half-written row survives.
 */
class CaptureService {

	/**
	 * How many times the transactional half of a capture is re-attempted when
	 * the database rolls it back through no fault of the submission.
	 */
	const PERSIST_ATTEMPTS = 6;

	/**
	 * The applications staff created in this request (Add application), as
	 * "site id:application id" => true. See {@see staff_created()}.
	 *
	 * @var array<string, bool>
	 */
	private static $staff_created = array();

	/**
	 * @var CandidateRepository
	 */
	private $candidates;

	/**
	 * @var ApplicationRepository
	 */
	private $applications;

	/**
	 * @var FileRepository
	 */
	private $files;

	/**
	 * @var ApplicationMetaRepository
	 */
	private $meta;

	/**
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * @var AuditLogger
	 */
	private $audit;

	/**
	 * Constructor (collaborators are injectable for tests).
	 *
	 * @param CandidateRepository|null       $candidates   Candidate repo.
	 * @param ApplicationRepository|null     $applications Application repo.
	 * @param FileRepository|null            $files        File repo.
	 * @param ApplicationMetaRepository|null $meta         Meta repo.
	 * @param ProtectedStorage|null          $storage      Storage.
	 * @param AuditLogger|null               $audit        Audit logger.
	 */
	public function __construct(
		?CandidateRepository $candidates = null,
		?ApplicationRepository $applications = null,
		?FileRepository $files = null,
		?ApplicationMetaRepository $meta = null,
		?ProtectedStorage $storage = null,
		?AuditLogger $audit = null
	) {
		$this->candidates   = $candidates ? $candidates : new CandidateRepository();
		$this->applications = $applications ? $applications : new ApplicationRepository();
		$this->files        = $files ? $files : new FileRepository();
		$this->meta         = $meta ? $meta : new ApplicationMetaRepository();
		$this->storage      = $storage ? $storage : new ProtectedStorage();
		$this->audit        = $audit ? $audit : new AuditLogger();
	}

	/**
	 * Whether a job is closed to the application this caller is making, as a
	 * ready-to-return error.
	 *
	 * A job accepts applications only while it is a published `vakanssi_job`
	 * that has not passed its closing date. The public listing and the apply CTA
	 * already hide anything else, so this is the enforcement that a crafted
	 * direct POST cannot bypass.
	 *
	 * Two further gates apply to the NATIVE intake endpoint only, and they are
	 * the reason `$native` exists. Both used to live in the renderer alone,
	 * which hid the form while leaving the write endpoint wide open: a crafted
	 * POST carrying a harvested time token still created applications, stored
	 * CVs and mailed confirmations.
	 *
	 *   - `vakanssi/intake/enabled` is documented as the master switch for the
	 *     native intake form ({@see ApplicationForm::render()}). A master switch
	 *     that only hides a form is not a switch.
	 *   - A job routed to an external ATS ({@see JobFields::META_APPLY_URL})
	 *     never renders the native form at all ({@see
	 *     \Vakanssi\Modules\Jobs\JobEligibility::apply_state()} returns
	 *     `APPLY_EXTERNAL`), so a POST at this endpoint for such a job did not
	 *     come from a form this plugin rendered.
	 *
	 * The two candidate-facing messages differ on purpose: a job with an
	 * external apply URL is not closed, it accepts applications somewhere else,
	 * and telling an applicant otherwise costs the employer a real candidate.
	 * Each message says only what the job page already says out loud, so
	 * nothing about the site's configuration leaks to an anonymous submitter.
	 *
	 * `$native` defaults to true, so the strict public reading is what a caller
	 * that forgets to think about it gets. wp-admin's "Add application" screen
	 * ({@see \Vakanssi\Modules\Pipeline\AddApplicationPage}) is the one caller
	 * that opts out: a recruiter logging a CV that arrived by email must still
	 * be able to do so for a job whose candidates apply through an external ATS,
	 * or on a site that has turned the public form off entirely. Expiry and the
	 * published-job check still apply to it, exactly as before.
	 *
	 * Deliberately side-effect free and public: {@see SubmissionHandler} calls it
	 * during the validation phase — BEFORE the abuse counters increment — so a
	 * POST to a closed listing is rejected without consuming a submission slot
	 * that a real applicant to some other job needs. `capture()` still calls it
	 * as the authoritative gate, so the check cannot be skipped by a caller that
	 * forgets it.
	 *
	 * @param int  $job_id       Job id.
	 * @param bool $native       Whether the caller is the native, candidate-facing
	 *                           intake endpoint. Default true (the strict reading).
	 * @param bool $has_password Answer as a visitor who has the job's password
	 *                           would be answered: the password check is passed
	 *                           and every other check still runs. For the
	 *                           storage notice, which asks whether ANY visitor
	 *                           could upload ({@see \Vakanssi\Admin\StorageNotice}).
	 *                           Default false.
	 * @return \WP_Error|null Error when closed, null when open.
	 */
	public static function job_closed( $job_id, $native = true, $has_password = false ) {
		$job_id = absint( $job_id );
		$post   = $job_id ? get_post( $job_id ) : null;

		if ( ! $post instanceof \WP_Post || JobPostType::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return new \WP_Error( 'vakanssi_invalid_job', __( 'This position is no longer accepting applications.', 'vakanssi' ) );
		}

		// Sample content never takes an application, from a visitor or from
		// staff. The status check above already refuses a job in the sample
		// status; this catches one an older version published with only the
		// flag, until the upgrade routine has moved it (SampleJobs).
		if ( SampleJobs::is_sample( $post ) ) {
			return new \WP_Error( 'vakanssi_sample_job', __( 'This position is no longer accepting applications.', 'vakanssi' ) );
		}

		// A password is per visitor. Staff adding an application ($native false)
		// are past this point only after the status check above; the public form
		// is hidden until the password cookie is present, and this is the same
		// predicate, so a forged POST cannot write a candidate the visitor was
		// not allowed to read about.
		if ( $native && ! $has_password && post_password_required( $post ) ) {
			return new \WP_Error( 'vakanssi_job_password', __( 'This position is no longer accepting applications.', 'vakanssi' ) );
		}

		$valid_through = (string) get_post_meta( $job_id, JobFields::META_VALID_THROUGH, true );
		if ( JobEligibility::closed_by_expiry( $job_id, $valid_through ) ) {
			return new \WP_Error( 'vakanssi_job_closed', __( 'This position is no longer accepting applications.', 'vakanssi' ) );
		}

		if ( ! $native ) {
			return null;
		}

		// Branch order mirrors JobEligibility::apply_state() exactly (expired,
		// then external, then "no native path"), so the endpoint and the page a
		// candidate is looking at can never disagree about which of the three
		// answers applies.
		if ( '' !== (string) get_post_meta( $job_id, JobFields::META_APPLY_URL, true ) ) {
			return new \WP_Error(
				'vakanssi_apply_external',
				__( 'Applications for this position are accepted on another site. Please use the Apply button on the job page.', 'vakanssi' )
			);
		}

		/** This filter is documented in {@see ApplicationForm::render()}. */
		if ( ! apply_filters( 'vakanssi/intake/enabled', true, $job_id ) ) {
			// Deliberately the same sentence the job page prints for this state
			// ({@see \Vakanssi\Modules\Jobs\JobDetails::apply_html()}).
			return new \WP_Error( 'vakanssi_intake_disabled', __( 'Online applications for this position open soon.', 'vakanssi' ) );
		}

		return null;
	}

	/**
	 * How a member of the public can apply to a job right now: through this
	 * plugin's own form (`form`), on another site (`external`), or not at all
	 * (an empty string).
	 *
	 * Two existing answers, never a third. The job page's own verdict
	 * ({@see JobEligibility::apply_state()}, which the apply button and the
	 * careers listing both switch on) decides whether the job offers a way
	 * to apply at all, so a staff screen counting open roles (Hiring HQ)
	 * never claims a role is open while its page says it is closed. The
	 * intake gate ({@see job_closed()}) then has to agree, which adds sample
	 * jobs, a password, the `vakanssi/intake/enabled` switch and the
	 * published-status check. Both read the closing date through
	 * {@see JobEligibility::closed_by_expiry()}, so an expired job that
	 * `vakanssi/intake/block_expired_jobs` keeps open counts here exactly
	 * when its page offers a way to apply.
	 *
	 * Read as the public would: a password is per visitor and `job_closed()`
	 * reads it through the current request's cookie, so a recruiter who once
	 * opened the job with its password would otherwise see it counted. And
	 * with the Application Intake module switched off there is no form and no
	 * endpoint, so only an external apply URL still takes applications.
	 *
	 * @param int $job_id Job id.
	 * @return string `form`, `external` or ''.
	 */
	public static function public_apply_route( $job_id ) {
		$post = get_post( absint( $job_id ) );
		if ( ! $post instanceof \WP_Post || '' !== (string) $post->post_password ) {
			return '';
		}

		$page   = ( new JobEligibility( new JobFields() ) )->apply_state( $post->ID );
		$closed = self::job_closed( $post->ID );

		if ( JobEligibility::APPLY_FORM === $page ) {
			return null === $closed && vakanssi_module_active( 'intake' ) ? 'form' : '';
		}

		if ( JobEligibility::APPLY_EXTERNAL === $page ) {
			return $closed instanceof \WP_Error && 'vakanssi_apply_external' === $closed->get_error_code() ? 'external' : '';
		}

		return '';
	}

	/**
	 * Whether an uploaded CV would be rejected, without storing it.
	 *
	 * Same gates `capture()` applies via the storage layer, run early and with
	 * no side effects, so {@see SubmissionHandler} can reject the wrong file
	 * type or an oversized file during the validation phase — ahead of the
	 * abuse counters. Delegates to this instance's storage so an injected
	 * storage double is honoured, exactly as `capture()` does.
	 *
	 * With `$veto` false the `vakanssi/storage/validate_file` veto is left
	 * out ({@see ProtectedStorage::check_upload()}), so the public form can
	 * report a wrong file with the other field problems without calling a
	 * site's veto callback for a submission its own checks refuse.
	 *
	 * @param array<string, mixed>|null $cv   A single $_FILES entry, or null.
	 * @param bool                      $veto Whether to run the extension veto. Default true.
	 * @return \WP_Error|null Error when the file is unusable, null otherwise.
	 */
	public function invalid_upload( $cv, $veto = true ) {
		if ( ! is_array( $cv ) || empty( $cv['name'] ) ) {
			return null;
		}

		$check = $veto ? $this->storage->validate_upload( $cv ) : $this->storage->check_upload( $cv );

		return is_wp_error( $check ) ? $check : null;
	}

	/**
	 * Capture an application.
	 *
	 * The CV bytes are stored ONCE, up front, and then the transactional half
	 * ({@see persist()}) may run more than once against them. That retry is
	 * not defensive padding: several people applying to the same job in the
	 * same instant deadlock inside the duplicate-active guard's `INSERT ...
	 * WHERE NOT EXISTS` (they contend for one index gap even though their rows
	 * do not collide), InnoDB rolls one transaction back, and the previous
	 * shape reported that to a real applicant as "We could not save your
	 * application" — the submission was simply lost. A rolled-back transaction
	 * has written nothing, so replaying it is safe, and the duplicate-active
	 * guard still makes a replay that races a genuine double-submit converge on
	 * one application rather than two.
	 *
	 * @param array<string, mixed>      $data   Sanitised submission data.
	 * @param array<string, mixed>|null $cv     A single $_FILES entry, or null.
	 * @param bool                      $native Whether this capture comes from
	 *                                          the native, candidate-facing
	 *                                          intake endpoint. Default true;
	 *                                          see {@see job_closed()} for what
	 *                                          the two readings differ on and
	 *                                          why the strict one is the
	 *                                          default.
	 * @return int|\WP_Error Application id, or an error.
	 */
	public function capture( array $data, $cv = null, $native = true ) {
		$job_id = isset( $data['job_id'] ) ? absint( $data['job_id'] ) : 0;
		$post   = $job_id ? get_post( $job_id ) : null;

		$closed = self::job_closed( $job_id, $native );
		if ( $closed ) {
			return $closed;
		}

		// Field lengths, checked here rather than left to the column widths.
		// Both writers reach this method (the public form and the staff "Add
		// application" screen) and neither capped anything, so a value longer
		// than its varchar failed the INSERT and came back as the generic
		// "We could not save your details. Please try again." — a dead end that
		// retrying never clears and that names no field. Ahead of the CV store
		// on purpose: a submission that cannot be saved should not put bytes on
		// disk first.
		$too_long = self::over_length( $data );
		if ( $too_long ) {
			return $too_long;
		}

		// The phone number as it is stored, so the `vakanssi/application/created`
		// payload (which the recruiter email reads) carries the same value as the
		// candidate record, not the raw text the record dropped.
		if ( isset( $data['phone'] ) ) {
			$data['phone'] = Sanitizer::without_null_bytes( self::normalized_phone( (string) $data['phone'] ) );
		}

		// 1. Validate + store the CV first, so a bad file fails before any DB write.
		$stored_cv = null;
		if ( is_array( $cv ) && ! empty( $cv['name'] ) ) {
			$stored_cv = $this->storage->store_upload( $cv );
			if ( is_wp_error( $stored_cv ) ) {
				return $stored_cv;
			}
		}

		for ( $attempt = 1; $attempt <= self::PERSIST_ATTEMPTS; $attempt++ ) {
			$result = $this->persist( $post, $job_id, $data, $stored_cv, $native );

			if ( ! is_wp_error( $result ) || 'vakanssi_persist_retry' !== $result->get_error_code() ) {
				return $result;
			}

			// The transaction was rolled back by the database, so nothing it
			// wrote survives and the stored CV bytes are still ours to reuse.
			// Back off a little between attempts so two deadlocked writers do
			// not simply re-collide in lockstep.
			if ( $attempt < self::PERSIST_ATTEMPTS ) {
				// Randomised, so a set of writers that deadlocked together do
				// not wake together and re-collide in lockstep.
				usleep( ( 10000 * $attempt ) + wp_rand( 0, 15000 ) );
			}
		}

		// Out of attempts: fail the way a genuine persistence failure always
		// has, including deleting the stored CV bytes.
		$this->delete_stored_cv( $stored_cv );

		return new \WP_Error( 'vakanssi_application', __( 'We could not save your application. Please try again.', 'vakanssi' ) );
	}

	/**
	 * How long a cover letter may be, in characters.
	 *
	 * Unlike the other capped fields this is a policy limit, not a column width:
	 * the cover letter lands in `application_meta.meta_value`, a `LONGTEXT`, so
	 * nothing downstream ever refused one. A QA pass pushed 60,000 characters
	 * through the public form anonymously and watched every one store and come
	 * back whole in the drawer payload; the only remaining ceilings were the
	 * per-IP throttle and PHP's `post_max_size`, neither of which is a field
	 * limit and neither of which produces an error an applicant can act on.
	 *
	 * 20,000 characters is roughly 3,000 words. No genuine cover letter is
	 * anywhere near it, and a candidate who pastes their whole CV in still fits.
	 * The point is that the field has a stated end, and that going past it is
	 * refused by name like every other field rather than silently accepted.
	 */
	const COVER_LETTER_MAX = 20000;

	/**
	 * Application meta key holding the details typed in that differ from the
	 * person's stored ones (JSON object of field => value). Candidate PII:
	 * the privacy export, the eraser and the retention purge cover it with
	 * the rest of the application's meta.
	 */
	const SUBMITTED_DETAILS_KEY = 'submitted_details';

	/**
	 * Prefix of a details-note field holding a re-apply's answer to one of the
	 * job's own questions (`answer:<question id>` => {label, answer}).
	 */
	const ANSWER_FIELD_PREFIX = 'answer:';

	/**
	 * The first field that is longer than we are willing to store.
	 *
	 * For most fields "willing" means the column width. The cover letter has no
	 * column width worth the name ({@see COVER_LETTER_MAX}), so its limit is a
	 * stated policy instead; it is enforced here, with the others, because this
	 * is the one place BOTH writers pass through.
	 *
	 * Lengths are counted in CHARACTERS ({@see char_length()}), which is how
	 * `varchar(n)` counts under utf8mb4, so a Hebrew or emoji name is measured
	 * the way MySQL measures it rather than in bytes.
	 *
	 * Public, static and without side effects, so {@see SubmissionHandler}
	 * can run it during its validation phase, ahead of the abuse counters: a
	 * letter pasted past the cap is an applicant's mistake, not abuse, and it
	 * used to spend one of the IP's five submissions an hour. `capture()` still
	 * runs it as the authoritative gate for both writers.
	 *
	 * @param array<string, mixed> $data Sanitised submission data.
	 * @return \WP_Error|null Error naming the field, or null when every field
	 *                        fits. Its data holds `'field' => <key>`.
	 */
	public static function over_length( array $data ) {
		foreach ( self::length_limits() as $field => $limit ) {
			$value = isset( $data[ $field ] ) ? (string) $data[ $field ] : '';

			if ( self::char_length( $value ) > $limit[0] ) {
				return new \WP_Error( 'vakanssi_field_too_long', self::too_long_message( $field ), array( 'field' => $field ) );
			}
		}

		// The source is set by the writer, not typed by an applicant: the
		// staff "Add application" screen takes it as free text, so its
		// varchar(64) is checked with the staff wording. Same error code and
		// `field` data as above.
		return CandidateRepository::too_long( array_intersect_key( $data, array( 'source' => true ) ) );
	}

	/**
	 * The message for a field that is longer than we are willing to store.
	 *
	 * Public so a caller that shows the error on a later request (the staff
	 * Add Application screen carries only the field key in its redirect) can
	 * rebuild the same sentence from that key.
	 *
	 * @param string $field Field key, e.g. `first_name`.
	 * @return string The message, or '' for a field without a length limit.
	 */
	public static function too_long_message( $field ) {
		$limits = self::length_limits();
		if ( ! isset( $limits[ $field ] ) ) {
			return '';
		}

		return sprintf(
			/* translators: %s: the name of a field on the application form, e.g. "first name". */
			__( 'Your %s is too long. Please shorten it and try again.', 'vakanssi' ),
			$limits[ $field ][1]
		);
	}

	/**
	 * The most characters a field accepts, or 0 for a field without a limit.
	 *
	 * The one source of each field's cap: {@see over_length()} enforces it, and
	 * {@see SubmissionHandler} keeps up to it when it hands an applicant's
	 * typing back after an error, so a value this method accepts is never cut
	 * on the way back to the form.
	 *
	 * @param string $field Field key, e.g. `cover_letter`.
	 * @return int
	 */
	public static function max_length( $field ) {
		$limits = self::length_limits();

		return isset( $limits[ $field ] ) ? (int) $limits[ $field ][0] : 0;
	}

	/**
	 * A value's length the way the limits above count it: in characters, with
	 * a CRLF line break counted once.
	 *
	 * Browsers submit every line break in a textarea as CRLF, while the
	 * field's `maxlength` counts it as ONE character. Counting the CR as well
	 * refused a letter the form itself had let the applicant type: 19,802
	 * characters over 200 lines arrive as 20,001. `mb_strlen()` is guarded
	 * because it is not compiled in everywhere; `strlen()` is the conservative
	 * fallback, refusing slightly earlier on multibyte input rather than
	 * letting the INSERT fail.
	 *
	 * @param string $value Value.
	 * @return int
	 */
	public static function char_length( $value ) {
		$value = str_replace( "\r\n", "\n", (string) $value );

		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	/**
	 * Each capped field's limit in characters and its name in a sentence.
	 *
	 * @return array<string, array{0: int, 1: string}>
	 */
	private static function length_limits() {
		return array(
			'first_name'   => array( 191, __( 'first name', 'vakanssi' ) ),
			'last_name'    => array( 191, __( 'last name', 'vakanssi' ) ),
			'email'        => array( 191, __( 'email address', 'vakanssi' ) ),
			'phone'        => array( 64, __( 'phone number', 'vakanssi' ) ),
			'location'     => array( 191, __( 'location', 'vakanssi' ) ),
			// Not a column width; see COVER_LETTER_MAX.
			'cover_letter' => array( self::COVER_LETTER_MAX, __( 'cover letter', 'vakanssi' ) ),
		);
	}

	/**
	 * The transactional half of {@see capture()} — everything from the
	 * candidate upsert to the commit and the `created` hook.
	 *
	 * Returns a `vakanssi_persist_retry` error when the database rolled the
	 * transaction back for a reason the submission cannot fix (a deadlock on
	 * the duplicate-active guard's insert). That error is internal: capture()
	 * either replays this method or converts it into the user-facing message,
	 * and it never reaches a caller.
	 *
	 * @param \WP_Post|null             $post      The job post.
	 * @param int                       $job_id    Job id.
	 * @param array<string, mixed>      $data      Sanitised submission data.
	 * @param array<string, mixed>|null $stored_cv Already-stored CV metadata, or null.
	 * @param bool                      $native    Whether the candidate applied themselves (see capture()).
	 * @return int|\WP_Error Application id, or an error.
	 */
	private function persist( $post, $job_id, array $data, $stored_cv, $native = true ) {
		// The remaining writes are wrapped in a transaction; on any failure we roll
		// back AND delete the already-stored CV bytes so nothing is left orphaned.
		$tx = new Transaction( 'capture' );

		// 2. Deduplicate / create the candidate. The details version before
		// it, so the audit row below can say whether this application changed
		// a returning candidate's details.
		$returning    = $this->candidates->find_by_identity( EmailIdentity::normalize( isset( $data['email'] ) ? sanitize_email( $data['email'] ) : '' ) );
		$differing    = array();
		$person       = array(
			'email'      => isset( $data['email'] ) ? sanitize_email( $data['email'] ) : '',
			'first_name' => isset( $data['first_name'] ) ? Sanitizer::without_null_bytes( sanitize_text_field( $data['first_name'] ) ) : '',
			'last_name'  => isset( $data['last_name'] ) ? Sanitizer::without_null_bytes( sanitize_text_field( $data['last_name'] ) ) : '',
			'phone'      => isset( $data['phone'] ) ? Sanitizer::without_null_bytes( $this->normalize_phone( $data['phone'] ) ) : '',
			'source'     => isset( $data['source'] ) ? Sanitizer::without_null_bytes( sanitize_text_field( $data['source'] ) ) : '',
		);
		$candidate_id = $this->candidates->upsert_by_identity( $person, $differing );

		// The details this submission gave at all: a field left blank says
		// nothing about the stored one (see keep_submitted_details()).
		$resubmitted = array();
		foreach ( CandidateRepository::DETAIL_FIELDS as $field ) {
			if ( isset( $person[ $field ] ) && '' !== trim( (string) $person[ $field ] ) ) {
				$resubmitted[] = $field;
			}
		}

		// An erasure, staff delete, merge or retention purge can remove or blank
		// the person between the upsert finding them and this application
		// committing. Lock the row, still at this address, until the commit; if
		// it is gone or no longer this address, resolve again with a current
		// read, which creates the person anew.
		if ( $candidate_id && ! $this->candidates->lock_existing( $candidate_id, EmailIdentity::normalize( $person['email'] ) ) ) {
			$candidate_id = $this->candidates->upsert_by_identity( $person, $differing, true );
		}

		if ( ! $candidate_id ) {
			return $this->fail( $tx, $stored_cv, 'vakanssi_candidate', __( 'We could not save your details. Please try again.', 'vakanssi' ) );
		}

		// A LinkedIn URL other than the person's stored one joins the details
		// note by the same rules (owner decision 2026-11-15).
		$linkedin = self::linkedin_url( $data );
		$on_file  = '' !== $linkedin ? (string) ( $this->candidates->get_meta( $candidate_id )['linkedin_url'] ?? '' ) : '';
		if ( '' !== $on_file ) {
			$resubmitted[] = 'linkedin_url';
			if ( self::linkedin_profile( $on_file ) !== self::linkedin_profile( $linkedin ) ) {
				$differing['linkedin_url'] = $linkedin;
			}
		}

		// 2b. Duplicate-active-application guard: a double-click or an anxious
		// resubmit must not create a second ACTIVE application, CV, or pipeline
		// card for the same candidate + job. A prior application that already
		// reached a terminal status — the real status set is active, rejected,
		// withdrawn, or hired; `anonymized` is NOT a status value, see {@see
		// ApplicationRepository::find_active_for_job_candidate()} — does NOT
		// block a legitimate re-application, and neither does a prior
		// application that was anonymized IN PLACE (status still 'active', but
		// excluded via `anonymized_at IS NULL` — see the same docblock) — only
		// a genuinely live ACTIVE one does. Treated as idempotent success: the
		// candidate upsert above still commits (it fills only details the
		// person was missing), but no second application/file row is written and the
		// "created" hook does not fire again (no duplicate confirmation email,
		// and nothing hooked to it runs twice). Not an enumeration oracle: the
		// submitter supplied their own email, so nothing here reveals
		// information they didn't already know.
		//
		// This is a cheap early exit for the common (non-concurrent) case
		// only — correctness does NOT depend on it. The atomic guarded insert
		// in step 3 below is the real guard: this same capture() is also the
		// shared write path for the admin "manually add application" screen
		// (see AddApplicationPage.php), so the guard governs both flows.
		//
		// The filter is resolved ONCE, here, and reused below to pick step 3's
		// insert method too — so `add_filter( '...', '__return_false' )`
		// disables the guard consistently everywhere, rather than only
		// skipping this fast-path check while the atomic insert still enforces
		// it underneath.
		$block_duplicate_active = (bool) apply_filters( 'vakanssi/intake/block_duplicate_active_application', true, $candidate_id, $job_id );

		if ( $block_duplicate_active ) {
			$existing_application_id = $this->applications->find_active_for_job_candidate( $job_id, $candidate_id );
			if ( $existing_application_id ) {
				if ( ! $tx->commit() ) {
					return $this->persist_retry();
				}

				// Merged into the note an earlier resend may have left, through
				// the live-row lock: a delete, erasure or purge may have
				// landed since the application was found. The resend's own
				// letter and answers join it rather than being dropped.
				$this->keep_resubmitted_content( (int) $existing_application_id, $data, $differing, $resubmitted );
				$this->keep_submitted_details( (int) $existing_application_id, $differing, $resubmitted, true );

				// The CV is the one thing a re-applying candidate is usually
				// here to fix. This branch used to delete it and answer
				// "Thank you", so someone who noticed they had attached the
				// wrong file could resubmit, be told it worked, and leave the
				// recruiter reading the wrong document. Everything else about
				// the resubmission is kept: details that differ from the
				// person's stored ones go on this application, just above.
				//
				// Attaching it to the SAME application preserves every property
				// this guard exists for: one application, one pipeline card, no
				// second `created` hook, so no duplicate confirmation email, and
				// nothing hooked to it runs twice.
				if ( ! empty( $data['attach_cv_on_reapply'] ) ) {
					$this->attach_reapplied_cv( (int) $existing_application_id, $candidate_id, $stored_cv );
				} else {
					$this->delete_stored_cv( $stored_cv );
				}

				// A resend that changed the details logs the same stamped row
				// as a new application (step 6), so an Edit details clash it
				// causes says the candidate applied again.
				$stamp = $this->details_stamp( $returning, $candidate_id, $native );
				if ( $stamp ) {
					$this->audit->log( 'application', (int) $existing_application_id, 'application_created', array_merge( array( 'job_id' => $job_id ), $stamp ) );
				}

				return $existing_application_id;
			}
		}

		// 3. Create the application with a job snapshot, consent, and retention.
		// When the guard is active, the insert itself re-checks — atomically,
		// as part of the SAME statement — that no live (active,
		// not-anonymized) application exists yet for this (job, candidate)
		// pair, via {@see
		// ApplicationRepository::insert_if_no_active_application_for_job_candidate()}.
		// The pre-check above is only a cheap early exit for the ordinary
		// sequential double-click; under REPEATABLE READ a plain "SELECT then
		// unconditional INSERT" lets two truly concurrent submissions both pass
		// that check and both insert an active application (the double-click
		// race). The guarded insert closes that: its NOT EXISTS predicate is
		// evaluated as part of the same INSERT, so nothing can land between
		// "check" and "write".
		$consent     = ! empty( $data['consent'] );
		$now         = current_time( 'mysql', true );
		$insert_data = array(
			'job_id'          => $job_id,
			'job_title'       => get_the_title( $post ),
			'candidate_id'    => $candidate_id,
			'stage_id'        => 0,
			'status'          => 'active',
			'source'          => isset( $data['source'] ) ? sanitize_text_field( $data['source'] ) : 'native',
			'payload'         => wp_json_encode( $this->payload( $data ) ),
			'consent_given'   => $consent ? 1 : 0,
			'consent_basis'   => $consent ? sanitize_text_field( isset( $data['consent_basis'] ) ? $data['consent_basis'] : 'consent' ) : '',
			'consent_at'      => $consent ? $now : null,
			'retention_until' => $this->retention_deadline( $consent ),
		);

		if ( ! $block_duplicate_active ) {
			// The guard is filtered off: restore the pre-guard behavior of
			// always creating a fresh row, with no existence check at all.
			$application_id = $this->applications->insert( $insert_data );

			if ( ! $application_id ) {
				return $this->fail( $tx, $stored_cv, 'vakanssi_application', __( 'We could not save your application. Please try again.', 'vakanssi' ) );
			}
		} else {
			$application_id = $this->applications->insert_if_no_active_application_for_job_candidate( $insert_data );

			if ( ApplicationRepository::WRITE_FAILED === $application_id ) {
				// The STATEMENT failed rather than the guard matching — in
				// practice an InnoDB deadlock, which has already rolled this
				// transaction back. There is no winner to adopt (the requests
				// racing us are OTHER candidates contending for the same index
				// gap, not a double-submit of this one), so polling for one
				// would only manufacture the "could not save" error that lost
				// real applications. Hand it back to capture() to replay.
				//
				// The rollback in persist_retry() is bookkeeping for Transaction's depth
				// counter; the database has already discarded the work. The
				// stored CV bytes are deliberately NOT deleted — the replay
				// reuses them.
				return $this->persist_retry( $tx );
			}

			if ( 0 === $application_id ) {
				// Either a concurrent request won the race (its active
				// application now exists) or the guarded insert genuinely
				// failed. A short bounded poll tells the two apart: the winner's commit can
				// still be momentarily invisible to this request's own read
				// the instant after the guarded insert reports 0 rows
				// affected.
				//
				// This poll runs INSIDE this
				// method's still-open transaction (opened above, before the
				// candidate upsert). Under MySQL's default REPEATABLE READ
				// isolation a PLAIN re-SELECT here would keep reusing the
				// consistent-read snapshot pinned at this transaction's FIRST
				// read — the candidate upsert's own find_by_identity() call,
				// taken before a concurrent winner's row existed — and could
				// never see the winner no matter how many times it polls,
				// falling through to a spurious "could not save" error on a
				// genuine (and otherwise harmless) double-click race. `true`
				// forces each poll to take a current, locking read instead
				// (mirrors {@see CandidateRepository::find_by_identity()}'s
				// identical `$for_update` seam and rationale for the
				// candidate-identity race).
				$existing_application_id = null;
				for ( $attempt = 0; $attempt < 3; $attempt++ ) {
					$existing_application_id = $this->applications->find_active_for_job_candidate( $job_id, $candidate_id, true );
					if ( $existing_application_id ) {
						break;
					}
					if ( $attempt < 2 ) {
						usleep( 20000 ); // 20ms; three attempts span at most ~40ms.
					}
				}

				if ( $existing_application_id ) {
					// Idempotent success — same shape as the fast-path check
					// above: the candidate upsert already committed, but no
					// second application/file row is written and the
					// "created" hook does not fire again.
					$tx->commit();
					$this->delete_stored_cv( $stored_cv );

					return $existing_application_id;
				}

				return $this->fail( $tx, $stored_cv, 'vakanssi_application', __( 'We could not save your application. Please try again.', 'vakanssi' ) );
			}
		}

		// 4. Link the stored CV. A failed pointer row must not leave orphaned bytes.
		if ( $stored_cv ) {
			$file_id = $this->files->insert(
				array(
					'application_id' => $application_id,
					'candidate_id'   => $candidate_id,
					'path'           => $stored_cv['path'],
					'filename'       => $stored_cv['filename'],
					'mime'           => $stored_cv['mime'],
					'size'           => $stored_cv['size'],
					'hash'           => $stored_cv['hash'],
				)
			);

			if ( ! $file_id ) {
				return $this->fail( $tx, $stored_cv, 'vakanssi_file', __( 'We could not save your application. Please try again.', 'vakanssi' ) );
			}
		}

		// 5. Store optional custom fields. Each write is checked: a deadlock
		// rolls the whole transaction back, and the writes after it would land
		// outside it, on an application that no longer exists.
		$ok = true;
		if ( ! empty( $data['cover_letter'] ) ) {
			$ok = (bool) $this->meta->add( $application_id, 'cover_letter', Sanitizer::without_null_bytes( sanitize_textarea_field( $data['cover_letter'] ) ) );
		}

		// Self-declared country (remote roles only) — validated against the ISO
		// list so only a real country code is ever stored.
		if ( $ok && ! empty( $data['applicant_country'] ) ) {
			$code = strtoupper( sanitize_text_field( $data['applicant_country'] ) );
			if ( isset( Iso::countries()[ $code ] ) ) {
				$ok = (bool) $this->meta->add( $application_id, 'country', $code );

				// Person attributes also seed the candidate (canonical), not just the
				// application, so the profile + drawer read one value. Only-if-empty:
				// an applicant can't overwrite a recruiter-curated country. Legacy
				// rows still resolve via PersonEnrichment's application_meta fallback.
				$existing_meta = $this->candidates->get_meta( $candidate_id );
				if ( $ok && empty( $existing_meta['country'] ) ) {
					$ok = $this->candidates->set_meta( $candidate_id, array( 'country' => $code ) );
				}
			}
		}

		// LinkedIn profile URL, as linkedin_url() kept it.
		if ( $ok && '' !== $linkedin ) {
			$ok = (bool) $this->meta->add( $application_id, 'linkedin_url', $linkedin );

			// Same only-if-empty seed as country, above.
			if ( $ok && '' === $on_file ) {
				$ok = $this->candidates->set_meta( $candidate_id, array( 'linkedin_url' => $linkedin ) );
			}
		}

		// Details typed in that differ from the person's stored ones, which
		// the upsert kept (see CandidateRepository::upsert_by_identity()).
		// A failed step or commit replays the whole save: never report an
		// application the database did not keep. Where the rollback undid
		// nothing (non-transactional tables), a replay would find this
		// application and take the resend branch, so it stands, logged.
		if ( ! $ok || ! $this->keep_submitted_details( $application_id, $differing, $resubmitted ) ) {
			if ( $tx->supported() ) {
				$tx->rollback();
				if ( null === $this->applications->find( (int) $application_id ) ) {
					return $this->persist_retry();
				}
			} else {
				$tx->commit();
			}
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the site owner's only signal; no dedicated logger exists, and the line carries no applicant data.
			error_log( sprintf( 'vakanssi: application %d was saved without all its details: a write failed and the database could not undo it.', (int) $application_id ) );
		} elseif ( ! $tx->commit() ) {
			return $this->persist_retry();
		}

		// 6. Audit + extension hook (after the commit, so observers see a durable row).
		// An application that changed a returning candidate's details records
		// the version it left and whether the candidate applied themselves, so
		// an Edit details clash it causes is not blamed on the last staff
		// editor (AbstractController::conflict_response()).
		$changes = array_merge( array( 'job_id' => $job_id ), $this->details_stamp( $returning, $candidate_id, $native ) );
		$this->audit->log( 'application', $application_id, 'application_created', $changes );

		if ( $stored_cv ) {
			$this->fire_cv_stored( $stored_cv, $application_id );
		}

		if ( ! $native ) {
			self::$staff_created[ self::staff_key( $application_id ) ] = true;
		}

		/**
		 * Fires after an application has been captured.
		 *
		 * The email module hooks this to send confirmations.
		 *
		 * @param int                  $application_id Application id.
		 * @param int                  $candidate_id   Candidate id.
		 * @param array<string, mixed> $data           Sanitised submission data.
		 */
		do_action( 'vakanssi/application/created', $application_id, $candidate_id, $data );

		return $application_id;
	}

	/**
	 * Keep the submitted details that differ from the person's stored ones on
	 * the application, for the drawer note ({@see submitted_details_note()}).
	 *
	 * Merged field by field into any note the application already has (a
	 * resend to the same job): a field given again and differing sets its
	 * value; a field given again and matching the person's record (or filling
	 * an empty one) is taken out of the note; a field left blank keeps what
	 * the note had. The row is removed when nothing is left.
	 *
	 * Public so the ATS candidate import keeps a later row's differing name
	 * or phone the same way (AtsImporter::import_row()).
	 *
	 * @param int                   $application_id Application id.
	 * @param array<string, string> $differing      Field => submitted value that differs.
	 * @param string[]              $resubmitted    Fields this submission gave a value for.
	 * @param bool                  $merge          Merge into a note the application may already have.
	 * @return bool Whether the note was kept (true when there was none to keep).
	 */
	public function keep_submitted_details( $application_id, array $differing, array $resubmitted, $merge = false ) {
		if ( ! $merge && array() === $differing ) {
			return true;
		}

		return $this->applications->write_while_live(
			'details_note',
			$application_id,
			function () use ( $application_id, $differing, $resubmitted, $merge ) {
				$note = array();
				if ( $merge ) {
					$row     = $this->meta->find_for( (int) $application_id, self::SUBMITTED_DETAILS_KEY );
					$decoded = $row ? json_decode( (string) $row['meta_value'], true ) : null;
					$note    = is_array( $decoded ) ? $decoded : array();
				}
				$before = $note;

				foreach ( $resubmitted as $field ) {
					if ( isset( $differing[ $field ] ) ) {
						$note[ $field ] = $differing[ $field ];
					} else {
						unset( $note[ $field ] );
					}
				}

				if ( $note !== $before || ! $merge ) {
					// A blank value deletes the row (ApplicationMetaRepository::set()).
					$this->meta->set( (int) $application_id, self::SUBMITTED_DETAILS_KEY, array() === $note ? '' : (string) wp_json_encode( $note ) );
				}

				return true;
			}
		);
	}

	/**
	 * Add a re-apply's cover letter and answers to the details note's fields
	 * when they differ from what the live application holds. The stored
	 * letter and answers stay as they are; a blank one says nothing, as for
	 * the other details (owner decision 1.3.18: differing values are kept
	 * for staff, never discarded).
	 *
	 * @param int                  $application_id The live application.
	 * @param array<string, mixed> $data           Submission data.
	 * @param array<string, mixed> $differing      Note values, by field; extended.
	 * @param string[]             $resubmitted    Fields this submission gave; extended.
	 * @return void
	 */
	private function keep_resubmitted_content( $application_id, array $data, array &$differing, array &$resubmitted ) {
		$letter = isset( $data['cover_letter'] ) && is_scalar( $data['cover_letter'] ) ? Sanitizer::without_null_bytes( sanitize_textarea_field( (string) $data['cover_letter'] ) ) : '';
		if ( '' !== trim( $letter ) ) {
			$resubmitted[] = 'cover_letter';
			$row           = $this->meta->find_for( $application_id, 'cover_letter' );
			if ( ! $row || (string) $row['meta_value'] !== $letter ) {
				$differing['cover_letter'] = $letter;
			}
		}
	}

	/**
	 * A LinkedIn URL reduced to the profile it names: host without `www.`,
	 * `m.` or linkedin.com's country prefix (`il.`), and path, lower case, with no
	 * trailing slash; scheme, query and fragment ignored.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function linkedin_profile( $url ) {
		$parts = wp_parse_url( strtolower( trim( $url ) ) );
		$host  = preg_replace( array( '/^(?:www|m)\./', '/^[a-z]{2}\.(linkedin\.com)$/' ), array( '', '$1' ), isset( $parts['host'] ) ? $parts['host'] : '' );

		return $host . untrailingslashit( isset( $parts['path'] ) ? $parts['path'] : '' );
	}

	/**
	 * The LinkedIn profile URL a submission gave, or '' when it gave none
	 * worth keeping: the field is off, or the value is not an http(s) URL of
	 * at most 255 characters, so junk and forged posts store nothing.
	 *
	 * @param array<string, mixed> $data Submission data.
	 * @return string
	 */
	private static function linkedin_url( array $data ) {
		if ( empty( $data['linkedin_url'] ) || ! is_string( $data['linkedin_url'] ) || ! vakanssi_setting( 'enable_linkedin', true ) ) {
			return '';
		}
		$url = esc_url_raw( $data['linkedin_url'], array( 'http', 'https' ) );

		return '' !== $url && preg_match( '#^https?://#', $url ) && strlen( $url ) <= 255 ? $url : '';
	}

	/**
	 * Whether staff created this application in the current request (the
	 * Add application screen, `$native` false), for a listener on
	 * `vakanssi/application/created` that must tell the two producers apart.
	 *
	 * @param int $application_id Application id.
	 * @return bool
	 */
	public static function staff_created( $application_id ) {
		return isset( self::$staff_created[ self::staff_key( $application_id ) ] );
	}

	/**
	 * The {@see $staff_created} key: the site as well as the id, since a
	 * multisite request can switch sites and ids repeat across sites.
	 *
	 * @param int $application_id Application id.
	 * @return string
	 */
	private static function staff_key( $application_id ) {
		return get_current_blog_id() . ':' . (int) $application_id;
	}

	/**
	 * The staff note for an application's stored submitted details, e.g.
	 * "Submitted with different details: phone number +972 50 000 0000, last
	 * name Levi." Empty when there are none. Plain text: the caller escapes.
	 *
	 * @param mixed $stored The stored meta value (JSON object of field => value).
	 * @return string
	 */
	public static function submitted_details_note( $stored ) {
		$values = is_string( $stored ) ? json_decode( $stored, true ) : null;
		$labels = array( 'linkedin_url' => __( 'LinkedIn', 'vakanssi' ) );
		foreach ( self::length_limits() as $field => $limit ) {
			$labels[ $field ] = $limit[1];
		}
		$parts = array();
		foreach ( is_array( $values ) ? $values : array() as $field => $value ) {
			if ( 0 === strpos( (string) $field, self::ANSWER_FIELD_PREFIX ) ) {
				// An answer to one of the job's own questions on a re-apply.
				if ( is_array( $value ) && isset( $value['label'], $value['answer'] ) && is_scalar( $value['label'] ) && is_scalar( $value['answer'] ) ) {
					/* translators: 1: a question on the application form, 2: the answer typed in. */
					$parts[] = sprintf( __( 'answer to “%1$s”: %2$s', 'vakanssi' ), (string) $value['label'], (string) $value['answer'] );
				}
				continue;
			}
			if ( isset( $labels[ $field ] ) && is_scalar( $value ) && '' !== (string) $value ) {
				$parts[] = $labels[ $field ] . ' ' . (string) $value;
			}
		}
		if ( array() === $parts ) {
			return '';
		}

		/* translators: %s: a list of fields and the values typed in, e.g. "phone number +972 50 000 0000, last name Levi". */
		return sprintf( __( 'Submitted with different details: %s.', 'vakanssi' ), implode( ', ', $parts ) );
	}

	/**
	 * The `changes` keys an `application_created` row carries when this
	 * submission raised a returning candidate's details version: the version
	 * it left and whether the candidate applied themselves. Empty when it
	 * changed nothing (AbstractController::details_cause() reads them).
	 *
	 * @param array<string, mixed>|null $returning    The candidate as found before the upsert, or null.
	 * @param int                       $candidate_id Candidate id.
	 * @param bool                      $native       Whether the candidate applied themselves.
	 * @return array<string, mixed>
	 */
	private function details_stamp( $returning, $candidate_id, $native ) {
		$now = $returning ? $this->candidates->find( $candidate_id ) : null;
		if ( ! $now || (int) $now['details_version'] <= (int) $returning['details_version'] ) {
			return array();
		}

		return array(
			'candidate_version' => (int) $now['details_version'],
			'reapplied'         => (bool) $native,
		);
	}

	/**
	 * Fire `vakanssi/cv/stored` for one already-durably-stored file, once its
	 * owning application is confirmed to exist (i.e. after commit).
	 *
	 * @param array<string, mixed> $stored_cv      Stored CV metadata ({@see ProtectedStorage::store_upload()}).
	 * @param int                  $application_id Application id.
	 * @return void
	 */
	private function fire_cv_stored( array $stored_cv, $application_id ) {
		/**
		 * Fires after a file is durably stored AND its owning application
		 * exists — once per stored file. Covers every ingress into
		 * protected storage: a public applicant's initial CV, a CV kept from
		 * a re-application (see {@see attach_reapplied_cv()}), and a file a
		 * staff member attaches to an existing application from wp-admin
		 * (see {@see \Vakanssi\Modules\Pipeline\ApplicationService::attach_file()}).
		 * The intended use is virus scanning / content DLP that needs to act
		 * on the bytes once they are safely linked to a record (see also the
		 * veto-only `vakanssi/storage/validate_file` filter, which runs
		 * earlier, before the bytes are written).
		 *
		 * @since 0.32.0
		 *
		 * @param string               $stored_path    Stored (randomised) relative filename —
		 *                                              resolve with {@see ProtectedStorage::resolve_path()}.
		 * @param int                  $application_id Application id.
		 * @param array<string, mixed> $meta           Original filename, mime, and size:
		 *                                              `{filename: string, mime: string, size: int}`.
		 */
		do_action(
			'vakanssi/cv/stored',
			(string) $stored_cv['path'],
			(int) $application_id,
			array(
				'filename' => (string) $stored_cv['filename'],
				'mime'     => (string) $stored_cv['mime'],
				'size'     => (int) $stored_cv['size'],
			)
		);
	}

	/**
	 * The internal error capture() answers by replaying persist(), reusing the
	 * stored CV bytes. Rolls back $tx when it is still open.
	 *
	 * @param Transaction|null $tx The open transaction, or null when already closed.
	 * @return \WP_Error
	 */
	private function persist_retry( $tx = null ) {
		if ( $tx ) {
			$tx->rollback();
		}

		return new \WP_Error( 'vakanssi_persist_retry', __( 'We could not save your application. Please try again.', 'vakanssi' ) );
	}

	/**
	 * Roll back the capture transaction, delete any stored CV bytes, and return
	 * the error — so a failed persistence never orphans an untracked file.
	 *
	 * @param Transaction               $tx        The open transaction.
	 * @param array<string, mixed>|null $stored_cv Stored CV metadata, or null.
	 * @param string                    $code      Error code.
	 * @param string                    $message   Error message.
	 * @return \WP_Error
	 */
	private function fail( Transaction $tx, $stored_cv, $code, $message ) {
		$tx->rollback();
		$this->delete_stored_cv( $stored_cv );

		return new \WP_Error( $code, $message );
	}

	/**
	 * Keep a re-applied CV by attaching it to the application that already
	 * exists, rather than discarding it.
	 *
	 * Two things it deliberately does NOT do:
	 *
	 *   - it never replaces the earlier file. The first CV is what the
	 *     candidate originally submitted, and overwriting it would destroy the
	 *     record of that on a path that is already GDPR-relevant;
	 *   - it never grows without bound. An identical resubmission (the ordinary
	 *     double-click, which is the most common way to reach this branch at
	 *     all) is recognised by content hash and skipped, and a hard ceiling
	 *     stops a determined resubmitter from filling protected storage. Past
	 *     the ceiling the bytes are deleted exactly as before.
	 *
	 * A failed pointer row must not leave orphaned bytes, so a failed insert
	 * deletes the file — the same contract step 4 keeps for a first application.
	 *
	 * @param int                       $application_id Existing application id.
	 * @param int                       $candidate_id   Candidate id.
	 * @param array<string, mixed>|null $stored_cv      Freshly stored CV metadata, or null.
	 * @return void
	 */
	private function attach_reapplied_cv( $application_id, $candidate_id, $stored_cv ) {
		if ( ! is_array( $stored_cv ) || empty( $stored_cv['path'] ) ) {
			return;
		}

		// persist() has already committed, so the application may be deleted
		// (erasure) or anonymised (retention purge) before this row lands:
		// write_while_live() keeps nothing then.
		$file_id = 0;
		$kept    = $this->applications->write_while_live(
			'reapply_cv',
			$application_id,
			function () use ( $application_id, $candidate_id, $stored_cv, &$file_id ) {
				$existing = (array) $this->files->for_application( $application_id );

				foreach ( $existing as $file ) {
					if ( '' !== (string) $stored_cv['hash'] && (string) $file['hash'] === (string) $stored_cv['hash'] ) {
						// Byte-identical to something already on the application: this
						// is a resubmit, not a correction. Nothing to keep.
						return false;
					}
				}

				/**
				 * Filters how many CVs one application may accumulate from repeated
				 * public applications.
				 *
				 * @param int $max            Maximum files per application. Default 10.
				 * @param int $application_id Application id.
				 */
				$max = (int) apply_filters( 'vakanssi/intake/max_files_per_application', 10, $application_id );

				if ( $max > 0 && count( $existing ) >= $max ) {
					return false;
				}

				$file_id = (int) $this->files->insert(
					array(
						'application_id' => $application_id,
						'candidate_id'   => (int) $candidate_id,
						'path'           => $stored_cv['path'],
						'filename'       => $stored_cv['filename'],
						'mime'           => $stored_cv['mime'],
						'size'           => $stored_cv['size'],
						'hash'           => $stored_cv['hash'],
					)
				);

				return $file_id > 0;
			}
		);

		if ( ! $kept ) {
			$this->delete_stored_cv( $stored_cv );
			return;
		}

		$this->audit->log( 'application', $application_id, 'cv_reattached', array( 'file_id' => (int) $file_id ) );

		// The row was committed while the live application was locked, so it
		// is safe to fire now.
		$this->fire_cv_stored( $stored_cv, $application_id );
	}

	/**
	 * Delete already-written CV bytes that end up unreferenced by any row —
	 * shared by {@see fail()} (rollback), the over-ceiling/duplicate-hash exits
	 * in {@see attach_reapplied_cv()}, and the duplicate-active-application
	 * return path in {@see capture()} when the caller has not opted into
	 * keeping it. All of them store the CV BEFORE the check that can decide it
	 * must not be linked to anything.
	 *
	 * @param array<string, mixed>|null $stored_cv Stored CV metadata, or null.
	 * @return void
	 */
	private function delete_stored_cv( $stored_cv ) {
		// Never bytes a file row points at (an earlier attempt's, on tables
		// that could not roll it back).
		$hash = is_array( $stored_cv ) && isset( $stored_cv['hash'] ) ? (string) $stored_cv['hash'] : '';
		$rows = '' !== $hash ? $this->files->paths_for_hashes( array( $hash ) ) : array();
		if ( isset( $rows[ $hash ] ) && in_array( (string) $stored_cv['path'], $rows[ $hash ], true ) ) {
			return;
		}
		if ( is_array( $stored_cv ) && ! empty( $stored_cv['path'] ) ) {
			$path = $this->storage->resolve_path( $stored_cv['path'] );
			if ( false !== $path ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * Build the stored JSON payload of non-column submission data.
	 *
	 * @param array<string, mixed> $data Submission data.
	 * @return array<string, mixed>
	 */
	private function payload( array $data ) {
		$payload = array(
			'ip_country' => isset( $data['ip_country'] ) ? sanitize_text_field( $data['ip_country'] ) : '',
			'referrer'   => isset( $data['referrer'] ) ? esc_url_raw( $data['referrer'] ) : '',
		);

		// The utm_* tags the applicant arrived with (LandingSource), only the
		// three known keys, as plain text. A `vakanssi/intake/data` filter
		// may have changed them, so they are sanitised again here.
		$utm = array();
		if ( isset( $data['utm'] ) && is_array( $data['utm'] ) ) {
			foreach ( array( 'source', 'medium', 'campaign' ) as $key ) {
				$value = isset( $data['utm'][ $key ] ) && is_scalar( $data['utm'][ $key ] ) ? Sanitizer::without_null_bytes( sanitize_text_field( (string) $data['utm'][ $key ] ) ) : '';
				if ( '' !== $value ) {
					$utm[ $key ] = $value;
				}
			}
		}
		if ( array() !== $utm ) {
			$payload['utm'] = $utm;
		}

		return $payload;
	}

	/**
	 * Normalise a submitted phone number: sanitise, strip anything but digits
	 * and common phone punctuation, collapse repeated whitespace, and reject
	 * strings with implausibly few or many digits (keeps original formatting
	 * otherwise, so legitimate international numbers survive intact).
	 *
	 * @param string $raw Raw submitted phone value.
	 * @return string
	 */
	private function normalize_phone( $raw ) {
		return self::normalized_phone( $raw );
	}

	/**
	 * The phone rule, in four regular expressions that PHP's `u` mode and
	 * JavaScript's `u` mode read the same way. careers.js gets them from the
	 * tel input (data-hp-phone-format, -dashes, -spaces, -pattern) and runs
	 * the same steps before submit; tests/fixtures/phone-rule.json holds both
	 * sides to the same answers.
	 *
	 * A number is normalised by Unicode class FIRST and judged after, so what
	 * the candidate cannot see never refuses their number:
	 *  1. PHONE_FORMAT is removed: every format character (Unicode's Cf),
	 *     which covers direction marks and isolates (a number pasted from a
	 *     right-to-left page carries them), zero-width characters and the
	 *     soft hyphen.
	 *  2. PHONE_DASHES become "-": every dash (Unicode's Pd, the en and em
	 *     dash, U+2010/2011 hyphens included), the minus sign U+2212 and the
	 *     slash.
	 *  3. Each run of PHONE_SPACES (every space separator, Unicode's Zs, and
	 *     ASCII whitespace) becomes one space, and leading and trailing spaces
	 *     go.
	 *  4. What is left must match PHONE_PATTERN: 4 to 20 digits, and only
	 *     digits, spaces and + ( ) . - otherwise. A letter ("ext 12") or any
	 *     other visible symbol is still refused.
	 * The stored value is that normalised text.
	 *
	 * The three classes list their characters (those of Unicode 17) instead
	 * of naming the class as `\p{Cf}`, `\p{Pd}` and `\p{Zs}`: each regular
	 * expression engine answers `\p{...}` from its own Unicode version. PCRE2
	 * 10.36 (Unicode 13, what MAMP's PHP 7.4 to 8.5 bundle) did not know
	 * U+0890, U+0891, U+13439 to U+1343F or U+2E5D and U+10D6E, which a
	 * current browser does, so the browser let such a number through and the
	 * server refused it. A listed character is the same character to both.
	 */
	const PHONE_FORMAT = "[\u{00AD}\u{0600}-\u{0605}\u{061C}\u{06DD}\u{070F}\u{0890}\u{0891}\u{08E2}\u{180E}\u{200B}-\u{200F}\u{202A}-\u{202E}\u{2060}-\u{2064}\u{2066}-\u{206F}\u{FEFF}\u{FFF9}-\u{FFFB}\u{110BD}\u{110CD}\u{13430}-\u{1343F}\u{1BCA0}-\u{1BCA3}\u{1D173}-\u{1D17A}\u{E0001}\u{E0020}-\u{E007F}]";

	/** Step 2 of the phone rule: see {@see PHONE_FORMAT}. */
	const PHONE_DASHES = "[\\-\u{058A}\u{05BE}\u{1400}\u{1806}\u{2010}-\u{2015}\u{2E17}\u{2E1A}\u{2E3A}\u{2E3B}\u{2E40}\u{2E5D}\u{301C}\u{3030}\u{30A0}\u{FE31}\u{FE32}\u{FE58}\u{FE63}\u{FF0D}\u{10D6E}\u{10EAD}\u{2212}/]";

	/** Step 3 of the phone rule: see {@see PHONE_FORMAT}. */
	const PHONE_SPACES = "[\u{0020}\u{00A0}\u{1680}\u{2000}-\u{200A}\u{202F}\u{205F}\u{3000}\\t\\n\\r\\f]+";

	/** Step 4 of the phone rule, anchored by callers: see {@see PHONE_FORMAT}. */
	const PHONE_PATTERN = '(?=(?:[^0-9]*[0-9]){4,20}[^0-9]*$)[0-9+ ().\-]+';

	/**
	 * Whether a phone number the applicant typed breaks the phone rule
	 * ({@see PHONE_FORMAT}). Blank is never a problem: the field is optional.
	 *
	 * The stored value used to drop a number that broke it silently, so the
	 * record said one thing and the recruiter email, which printed the typed
	 * value, another. The public form now refuses such a number and names the
	 * rule instead ({@see SubmissionHandler::handle()}).
	 *
	 * @param string $raw The phone number as submitted.
	 * @return bool
	 */
	public static function phone_problem( $raw ) {
		$phone = self::phone_text( $raw );
		if ( '' === $phone ) {
			return false;
		}

		return 1 !== preg_match( '~^(?:' . self::PHONE_PATTERN . ')$~u', $phone );
	}

	/**
	 * What the applicant is told about a phone number {@see phone_problem()}
	 * refuses. The apply form gives careers.js the same sentence.
	 *
	 * @return string
	 */
	public static function phone_message() {
		return __( 'Please check your phone number: use only digits, spaces, brackets, dots, dashes, slashes and a plus sign (4 to 20 digits), or leave it blank.', 'vakanssi' );
	}

	/**
	 * The phone number as it is stored: steps 1-3 of the phone rule
	 * ({@see PHONE_FORMAT}).
	 *
	 * Neither of the plugin's own writers reaches the fallback: the public
	 * form ({@see SubmissionHandler::handle()}) and, since 1.3.11, the staff
	 * Add application screen refuse a number that breaks step 4 before they
	 * call capture(). It stays for other code that calls capture(), and keeps
	 * what 1.3.8 kept: anything but digits and + ( ) . - and spaces is
	 * dropped, and fewer than 4 or more than 20 digits store ''.
	 *
	 * @param string $raw Raw submitted phone value.
	 * @return string
	 */
	public static function normalized_phone( $raw ) {
		$phone = self::phone_text( $raw );
		if ( '' === $phone || 1 === preg_match( '~^(?:' . self::PHONE_PATTERN . ')$~u', $phone ) ) {
			return $phone;
		}

		$phone  = trim( (string) preg_replace( '/ +/', ' ', (string) preg_replace( '/[^0-9+ ().\-]/', '', $phone ) ), ' ' );
		$digits = strlen( (string) preg_replace( '/\D/', '', $phone ) );

		return $digits >= 4 && $digits <= 20 ? $phone : '';
	}

	/**
	 * A phone number a member of staff typed (the drawer, the candidate
	 * profile, Add candidate), by the apply form's own rule
	 * ({@see PHONE_FORMAT}): the normalised text to store, or the apply
	 * form's message when the rule refuses it. Staff get the same rule as
	 * candidates so the records agree on what a phone number is; until
	 * 1.3.10 a staff entry was stored as typed.
	 *
	 * @param string $raw The phone number as typed.
	 * @return string|\WP_Error
	 */
	public static function checked_phone( $raw ) {
		if ( self::phone_problem( $raw ) ) {
			return new \WP_Error(
				'vakanssi_invalid_phone',
				self::phone_message(),
				array(
					'status' => 400,
					'field'  => 'phone',
				)
			);
		}

		return self::phone_text( $raw );
	}

	/**
	 * An imported phone number: the normalised text when it meets the phone
	 * rule ({@see PHONE_FORMAT}), otherwise the number as the source plugin
	 * stored it. An import copies another plugin's record, so it never
	 * refuses or rewrites a number it cannot fit the rule to: that would
	 * lose the only phone number the site holds for that person.
	 *
	 * @param string $raw The phone number from the source record.
	 * @return string
	 */
	public static function imported_phone( $raw ) {
		return self::phone_problem( $raw ) ? sanitize_text_field( (string) $raw ) : self::phone_text( $raw );
	}

	/**
	 * Steps 1-3 of the phone rule ({@see PHONE_FORMAT}), after WordPress's
	 * own text sanitising.
	 *
	 * @param string $raw Raw submitted phone value.
	 * @return string
	 */
	private static function phone_text( $raw ) {
		$phone = sanitize_text_field( (string) $raw );
		foreach (
			array(
				'~' . self::PHONE_FORMAT . '~u' => '',
				'~' . self::PHONE_DASHES . '~u' => '-',
				'~' . self::PHONE_SPACES . '~u' => ' ',
			) as $pattern => $replacement
		) {
			$next = preg_replace( $pattern, $replacement, $phone );
			// Null only for invalid UTF-8, which sanitize_text_field() never
			// returns; such a value is then judged as it stands.
			$phone = null === $next ? $phone : $next;
		}

		// Spaces only: step 3 has already made every space separator one,
		// and careers.js trims exactly the same way.
		return trim( $phone, ' ' );
	}

	/**
	 * Compute the retention deadline (GMT mysql datetime).
	 *
	 * @param bool $consent Whether the candidate consented to longer storage.
	 * @return string
	 */
	private function retention_deadline( $consent ) {
		// The admin-configured windows (Settings → General → Data retention)
		// seed the filter's default; a filter callback still wins, so code
		// overrides keep working exactly as before the setting existed.
		$default = $consent
			? (int) vakanssi_setting( 'retention_months_consent', 24 )
			: (int) vakanssi_setting( 'retention_months_no_consent', 6 );

		$months = (int) apply_filters( 'vakanssi/retention/months', $default, $consent );
		$months = max( 1, $months );

		return gmdate( 'Y-m-d H:i:s', strtotime( "+{$months} months" ) );
	}
}
