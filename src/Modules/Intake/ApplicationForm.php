<?php
/**
 * Native application form renderer.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake;

use Vakanssi\Modules\Email\EmailTemplates;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\SampleJobs;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Support\ClientIp;
use Vakanssi\Support\Iso;
use Vakanssi\Support\RateCounter;
use Vakanssi\Support\Svg;
use Vakanssi\Support\VisibleText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the built-in application form and injects it into single job pages via
 * the Jobs module's `vakanssi/jobs/apply_markup` seam (so it only appears when a job
 * has no external apply URL). Also surfaces the success/error notice after a
 * post-redirect-get submission.
 */
class ApplicationForm {

	/**
	 * Transient key prefix for a retry payload (message + retained values).
	 */
	const RETRY_PREFIX = 'vakanssi_apply_retry_';

	/**
	 * How long a retry payload survives. Short: it holds the applicant's own
	 * personal data, and it is consumed on the very next page view.
	 */
	const RETRY_TTL = 900; // 15 minutes.

	/**
	 * Spam guard (supplies the hidden anti-spam fields).
	 *
	 * @var SpamGuard
	 */
	private $spam;

	/**
	 * Values the applicant submitted on a failed attempt, consumed once by
	 * render() so the form can hand their work back.
	 *
	 * @var array<string, mixed>
	 */
	private $retry = array();

	/**
	 * Whether the current render follows a failed submission that carried values.
	 *
	 * @var bool
	 */
	private $is_retry = false;

	/**
	 * Whether this request's form already printed the redirect notice.
	 *
	 * The footer prints the same notice when the form is not on the page
	 * (a wrong job, a draft, a password-protected listing). It must not
	 * print a second copy on the job page, where render() already did.
	 *
	 * @var bool
	 */
	private $notice_rendered = false;

	/**
	 * This request's redirect notice, built once (null until then).
	 *
	 * Building it consumes the single-use retry payload. The form can render
	 * more than once in a request (an SEO plugin reading the job's content in
	 * the head, then the page itself), and before this a hidden first pass used
	 * the payload up, so the form the candidate saw said only "could not be
	 * submitted" instead of the reason.
	 *
	 * @var string|null
	 */
	private $notice_html = null;

	/**
	 * Constructor.
	 *
	 * @param SpamGuard $spam Spam guard.
	 */
	public function __construct( SpamGuard $spam ) {
		$this->spam = $spam;
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'vakanssi/jobs/apply_markup', array( $this, 'render' ), 10, 2 );
		add_filter( 'vakanssi/jobs/has_apply_path', array( $this, 'provides_apply_path' ), 10, 2 );
		// First on `wp`, so a hidden render hooked earlier on `wp` (which uses
		// up the retry payload) cannot have its notice cleared afterwards.
		add_action( 'wp', array( $this, 'reset_request_state' ), PHP_INT_MIN );
		add_action( 'template_redirect', array( $this, 'enqueue_standalone_notice' ) );
		add_action( 'wp_footer', array( $this, 'render_standalone_notice' ) );
	}

	/**
	 * Whether the intake form provides the apply path for a job.
	 *
	 * Used by job eligibility: a job with the native form enabled has an apply path.
	 *
	 * @param bool $has     Current value.
	 * @param int  $post_id Job id.
	 * @return bool
	 */
	public function provides_apply_path( $has, $post_id ) {
		return $has ? $has : (bool) apply_filters( 'vakanssi/intake/enabled', true, $post_id );
	}

	/**
	 * Render the form (replaces the default apply markup).
	 *
	 * @param string $default Default markup from the Jobs module.
	 * @param int    $post_id Job id.
	 * @return string
	 */
	public function render( $default, $post_id ) {
		/**
		 * Master switch for the native intake form.
		 *
		 * Returning false does not merely hide the form: it also closes the
		 * public write endpoint for that job, because
		 * {@see CaptureService::job_closed()} applies this same filter as the
		 * authoritative gate. Before that it hid the form only, so a crafted
		 * POST still created applications.
		 *
		 * @param bool $enabled Whether the native form is available.
		 * @param int  $post_id Job id.
		 */
		if ( ! apply_filters( 'vakanssi/intake/enabled', true, $post_id ) ) {
			return $default;
		}
		if ( JobPostType::POST_TYPE !== get_post_type( $post_id ) || 'publish' !== get_post_status( $post_id ) ) {
			return $default;
		}
		// Same predicate as CaptureService::job_closed(), so the form and the
		// endpoint it posts to can never disagree about a sample job.
		if ( SampleJobs::is_sample( $post_id ) ) {
			return $default;
		}

		wp_enqueue_style( 'vakanssi-careers' );
		// Progressive-enhancement double-submit guard (see careers.js's initApplyForm);
		// with this script off the form still fully works, just without the guard.
		// It also moves focus to the confirmation panel below.
		wp_enqueue_script( 'vakanssi-careers' );

		// After a successful submission the form gives way to a confirmation
		// panel. Leaving the empty form under a one-line notice said nothing
		// about what happens next and invited a second submission. The state
		// is this request's own: ?vakanssi_applied only ever arrives on the
		// redirect, and enqueue_standalone_notice() has already marked the
		// response uncacheable for page caches and proxies.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display of the requester's own redirect state.
		if ( isset( $_GET['vakanssi_applied'] ) ) {
			$this->notice_rendered = true;

			return $this->sent_panel( (int) $post_id );
		}

		$notice        = $this->notice();
		$require       = (bool) apply_filters( 'vakanssi/intake/require_consent', true );
		$show_linkedin = (bool) vakanssi_setting( 'enable_linkedin', true );

		// Reflect the admin's accepted-CV-types setting in the picker: the
		// `accept` hint filters the file dialog, and the label states the formats
		// in human terms. Server-side validation stays authoritative.
		$cv_exts   = ProtectedStorage::enabled_cv_extensions();
		$cv_accept = '.' . implode( ',.', $cv_exts );
		$cv_labels = array();
		foreach ( $cv_exts as $cv_ext ) {
			$cv_labels[] = ( 'pdf' === $cv_ext )
				? _x( 'PDF', 'CV file format', 'vakanssi' )
				: _x( 'Word', 'CV file format', 'vakanssi' );
		}
		// The joiner is translatable too: a hard-coded " or " leaks English into
		// an otherwise-localized label (e.g. Hebrew renders "... PDF or Word ...").
		$cv_formats = implode( _x( ' or ', 'file format list separator', 'vakanssi' ), array_values( array_unique( $cv_labels ) ) );
		$cv_max_mb  = max( 1, (int) round( ( new ProtectedStorage() )->max_upload_size() / MB_IN_BYTES ) );

		// Remote roles carry an eligible-country list; ask applicants (optionally)
		// where they are based so recruiters can spot out-of-region applications.
		$job            = ( new JobFields() )->get( $post_id );
		$is_remote      = 'remote' === $job['workplace'];
		$eligible_names = $is_remote ? $this->country_names( (array) $job['remote_countries'] ) : '';

		ob_start();
		?>
		<div class="vakanssi-apply-form" id="vakanssi-apply">
			<h3><?php esc_html_e( 'Apply for this position', 'vakanssi' ); ?></h3>
			<?php echo wp_kses_post( $notice ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="vakanssi-form">
				<input type="hidden" name="action" value="vakanssi_apply" />
				<input type="hidden" name="job_id" value="<?php echo esc_attr( (string) $post_id ); ?>" />
				<?php wp_nonce_field( 'vakanssi_apply_' . $post_id, 'vakanssi_apply_nonce' ); ?>
				<?php $this->spam->print_fields(); ?>

				<p class="vakanssi-field vakanssi-field--half">
					<label for="vakanssi_first_name"><?php esc_html_e( 'First name', 'vakanssi' ); ?> <span aria-hidden="true">*</span></label>
					<input type="text" id="vakanssi_first_name" name="first_name" value="<?php echo esc_attr( $this->retry_value( 'first_name' ) ); ?>" required />
				</p>
				<p class="vakanssi-field vakanssi-field--half">
					<label for="vakanssi_last_name"><?php esc_html_e( 'Last name', 'vakanssi' ); ?> <span aria-hidden="true">*</span></label>
					<input type="text" id="vakanssi_last_name" name="last_name" value="<?php echo esc_attr( $this->retry_value( 'last_name' ) ); ?>" required />
				</p>
				<p class="vakanssi-field vakanssi-field--half">
					<label for="vakanssi_email"><?php esc_html_e( 'Email', 'vakanssi' ); ?> <span aria-hidden="true">*</span></label>
					<input type="email" id="vakanssi_email" name="email" dir="ltr" value="<?php echo esc_attr( $this->retry_value( 'email' ) ); ?>" required />
				</p>
				<p class="vakanssi-field vakanssi-field--half">
					<label for="vakanssi_phone"><?php esc_html_e( 'Phone', 'vakanssi' ); ?></label>
					<input type="tel" id="vakanssi_phone" name="phone" dir="ltr" value="<?php echo esc_attr( $this->retry_value( 'phone' ) ); ?>" />
				</p>
				<?php if ( $show_linkedin ) : ?>
					<p class="vakanssi-field">
						<label for="vakanssi_linkedin"><?php esc_html_e( 'LinkedIn profile', 'vakanssi' ); ?></label>
						<input type="url" id="vakanssi_linkedin" name="linkedin_url" dir="ltr" maxlength="255" placeholder="https://www.linkedin.com/in/…" value="<?php echo esc_attr( $this->retry_value( 'linkedin_url' ) ); ?>" />
					</p>
				<?php endif; ?>
				<?php if ( $is_remote ) : ?>
					<p class="vakanssi-field">
						<label for="vakanssi_country"><?php esc_html_e( 'Where are you based? (optional)', 'vakanssi' ); ?></label>
						<select id="vakanssi_country" name="applicant_country">
							<option value=""><?php esc_html_e( 'Select country', 'vakanssi' ); ?></option>
							<?php foreach ( Iso::countries() as $code => $name ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $this->retry_value( 'applicant_country' ), $code ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php if ( '' !== $eligible_names ) : ?>
							<span class="vakanssi-field-note">
								<?php
								printf(
									/* translators: %s: comma-separated list of eligible countries. */
									esc_html__( 'This role is open to applicants based in: %s.', 'vakanssi' ),
									esc_html( $eligible_names )
								);
								?>
							</span>
						<?php endif; ?>
					</p>
				<?php endif; ?>
				<p class="vakanssi-field">
					<label for="vakanssi_cv">
					<?php
						/* translators: 1: accepted CV formats, e.g. "PDF or Word"; 2: max size in MB. */
						printf( esc_html__( 'CV / Résumé (%1$s, max %2$d MB)', 'vakanssi' ), esc_html( $cv_formats ), (int) $cv_max_mb );
					?>
					<span aria-hidden="true">*</span></label>
					<input type="file" id="vakanssi_cv" name="vakanssi_cv" accept="<?php echo esc_attr( $cv_accept ); ?>" required />
				</p>
				<p class="vakanssi-field">
					<label for="vakanssi_cover_letter"><?php esc_html_e( 'Cover letter', 'vakanssi' ); ?></label>
					<?php // maxlength stops the paste in the browser; CaptureService::over_length() is the real gate, since nothing client-side is a control. ?>
					<textarea id="vakanssi_cover_letter" name="cover_letter" rows="5" maxlength="<?php echo esc_attr( (string) CaptureService::COVER_LETTER_MAX ); ?>"><?php echo esc_textarea( $this->retry_value( 'cover_letter' ) ); ?></textarea>
				</p>

				<?php
				// Extra fields added through the form-fields seam are part of the
				// application content, so they render with the fields above — the
				// consent checkbox stays the final acknowledgement right before the
				// submit button.
				do_action( 'vakanssi/intake/form_fields', $post_id, $this->retry_values() );
				?>

				<?php if ( $require ) : ?>
					<p class="vakanssi-field vakanssi-consent">
						<label>
							<input type="checkbox" name="consent" value="1" <?php checked( '' !== $this->retry_value( 'consent' ) ); ?> required />
							<?php
							// The span keeps the flex label at exactly two items, so the
							// privacy-policy link flows inline with the sentence instead
							// of becoming its own flex column that wraps on the far side.
							?>
							<?php
							// The label is filterable (vakanssi/intake/consent_label).
							// Removed first: wp_kses_post() alone would keep a
							// <script> or <style> body as visible text, and the
							// form's outer escape would then see only text.
							?>
							<span class="vakanssi-consent-text"><?php echo wp_kses_post( Svg::strip_unsafe_elements( $this->consent_label() ) ); ?></span>
						</label>
					</p>
				<?php endif; ?>

				<p class="vakanssi-submit">
					<?php
					// data-hp-busy-text carries the localized busy label to careers.js's
					// double-submit guard (this form has no build step / wp.i18n; every
					// other localized string careers.js needs is passed the same way —
					// see data-hp-count-one/-many on the jobs listing).
					// has-background / has-text-color: core's "this colour was chosen"
					// classes. Twenty Twenty-One paints every other button in its own
					// charcoal at (0,3,1), more than careers.css may weigh without also
					// beating a site owner's CSS; it skips buttons that carry these.
					// bin/check-frontend-css.php fails without them.
					?>
					<button type="submit" class="vakanssi-apply-button has-background has-text-color" data-hp-busy-text="<?php esc_attr_e( 'Submitting…', 'vakanssi' ); ?>"><?php esc_html_e( 'Submit application', 'vakanssi' ); ?></button>
					<?php
					// The optional retention disclosure is fine print beneath the button,
					// the way sign-up and checkout forms carry their "by continuing" line:
					// out of the eye path, found by whoever looks for it. It still depends
					// on the consent checkbox being required, because the window it states
					// is the with-consent one.
					$retention_note = $require ? $this->retention_note() : '';
					?>
					<?php if ( '' !== $retention_note ) : ?>
						<span class="vakanssi-field-note vakanssi-retention-note"><?php echo esc_html( $retention_note ); ?></span>
					<?php endif; ?>
				</p>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The confirmation panel shown in place of the form after a successful
	 * application.
	 *
	 * Says what happens next, and only what is true: the confirmation email
	 * line appears only when this submission queued that email and it will
	 * send. A re-apply to the same role, a `vakanssi/email/notify_applicant`
	 * veto, a disabled template and a switched-off Email module all leave it
	 * out. No applicant data is shown: the redirect carries none, by design. careers.js moves focus here so a screen reader
	 * announces the result instead of starting again at the top of the page.
	 *
	 * @param int $post_id Job id.
	 * @return string
	 */
	private function sent_panel( $post_id ) {
		$steps = array();
		// The handler adds vakanssi_emailed only when this submission queued a
		// confirmation that will send (SubmissionHandler::succeed()). Checked
		// against the template again in case it was switched off since.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display of the requester's own redirect state.
		if ( isset( $_GET['vakanssi_emailed'] ) && ( new EmailTemplates() )->is_enabled( 'confirmation' ) ) {
			$steps[] = __( 'A confirmation email is on its way to the address you gave.', 'vakanssi' );
		}
		$steps[] = __( 'The hiring team will review your application.', 'vakanssi' );

		ob_start();
		?>
		<div class="vakanssi-apply-form" id="vakanssi-apply">
			<div class="vakanssi-apply-sent" role="region" aria-labelledby="vakanssi-apply-sent-title" data-hp-apply-sent>
				<span class="vakanssi-apply-sent__icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"></path></svg></span>
				<h3 class="vakanssi-apply-sent__title" id="vakanssi-apply-sent-title"><?php esc_html_e( 'Application received', 'vakanssi' ); ?></h3>
				<p class="vakanssi-apply-sent__lead">
					<?php
					// The title as the page heading and the confirmation email print it
					// (every the_title filter), but read off a copy with no password:
					// core prefixes "Protected:" to a password job's title, and the
					// panel only shows once that password has been entered.
					$job_post  = get_post( $post_id );
					$job_title = $job_post ? trim( wp_strip_all_tags( get_the_title( new \WP_Post( (object) array_merge( get_object_vars( $job_post ), array( 'post_password' => '' ) ) ) ) ) ) : '';
					// Blank when nothing visible is left (a lone &nbsp; or zero-width
					// space included, {@see VisibleText}); the check decodes, the
					// printed title does not.
					if ( ! VisibleText::has_visible( html_entity_decode( $job_title, ENT_QUOTES, 'UTF-8' ) ) ) {
						$job_title = '';
					}
					if ( '' === $job_title ) {
						// An untitled job: the sentence 1.1.2 showed for every job,
						// never "Thank you for applying for ." with a blank title.
						esc_html_e( 'Thank you, your application has been received.', 'vakanssi' );
					} else {
						/* translators: %s: job title. */
						printf( esc_html__( 'Thank you for applying for %s.', 'vakanssi' ), esc_html( $job_title ) );
					}
					?>
				</p>
				<p class="vakanssi-apply-sent__next"><?php esc_html_e( 'What happens next', 'vakanssi' ); ?></p>
				<ol class="vakanssi-apply-sent__steps">
					<?php foreach ( $steps as $step ) : ?>
						<li><?php echo esc_html( $step ); ?></li>
					<?php endforeach; ?>
				</ol>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Comma-separated country names for a list of ISO codes (unknown codes
	 * skipped).
	 *
	 * @param array<int, string> $codes ISO alpha-2 codes.
	 * @return string
	 */
	private function country_names( array $codes ) {
		$countries = Iso::countries();
		$names     = array();
		foreach ( $codes as $code ) {
			$code = strtoupper( (string) $code );
			if ( isset( $countries[ $code ] ) ) {
				$names[] = $countries[ $code ];
			}
		}

		return implode( ', ', $names );
	}

	/**
	 * The consent checkbox label (with optional privacy-policy link).
	 *
	 * @return string
	 */
	private function consent_label() {
		$privacy_url = get_privacy_policy_url();
		$base        = __( 'I consent to the storage and processing of my personal data for this application.', 'vakanssi' );

		if ( $privacy_url ) {
			$base .= ' ' . sprintf(
				/* translators: %s: privacy policy URL. */
				'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
				esc_url( $privacy_url ),
				esc_html__( 'Privacy policy', 'vakanssi' )
			);
		}

		/**
		 * Filter the consent checkbox label HTML.
		 *
		 * @param string $base The default label.
		 */
		return (string) apply_filters( 'vakanssi/intake/consent_label', $base );
	}

	/**
	 * A short, plain-language disclosure of how long the applicant's data is
	 * kept, rendered as fine print beneath the submit button only when the site
	 * owner opts in (Settings > General > Data retention > "Show on the apply
	 * form"). Off by default: the retention
	 * statement is the site's privacy policy's to make, and the consent
	 * checkbox already links there; the plugin should not put legal copy on a
	 * customer's careers page unasked. When on, it uses the same with-consent
	 * window (and `vakanssi/retention/months` filter) the capture path
	 * applies, so what's shown is what's enforced.
	 *
	 * @return string The note, or '' to render nothing.
	 */
	private function retention_note() {
		if ( empty( vakanssi_setting( 'retention_note_on_form', false ) ) ) {
			return '';
		}

		$default = (int) vakanssi_setting( 'retention_months_consent', 24 );
		$months  = (int) apply_filters( 'vakanssi/retention/months', $default, true );
		if ( $months < 1 ) {
			return '';
		}

		$note = sprintf(
			/* translators: %d: number of months applicant data is retained. */
			_n(
				'We keep your application for up to %d month, then delete it.',
				'We keep your application for up to %d months, then delete it.',
				$months,
				'vakanssi'
			),
			$months
		);

		/**
		 * Filter the retention disclosure shown beneath the submit button.
		 *
		 * @param string $note   The default note ('' hides it).
		 * @param int    $months The resolved retention window in months.
		 */
		return (string) apply_filters( 'vakanssi/intake/retention_note', $note, $months );
	}

	/**
	 * Start each request with no notice built and no answers handed back.
	 *
	 * One request is one page in production, so this changes nothing there. It
	 * keeps the once-per-request notice from carrying over when a process
	 * serves more than one main query (the test suite does).
	 *
	 * @return void
	 */
	public function reset_request_state() {
		$this->notice_html     = null;
		$this->notice_rendered = false;
		$this->retry           = array();
		$this->is_retry        = false;
	}

	/**
	 * Load the careers sheet when a refusal lands somewhere other than the form.
	 *
	 * @return void
	 */
	public function enqueue_standalone_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display of own redirect state.
		if ( isset( $_GET['vakanssi_apply_error'] ) || isset( $_GET['vakanssi_applied'] ) ) {
			// This page now carries one applicant's result (and, after an error,
			// their retained answers): a page cache must not replay it.
			// Header-driven caches (reverse proxies, CDNs) ignore the constant.
			nocache_headers();
			\Vakanssi\Support\PageCache::bypass();
			wp_enqueue_style( 'vakanssi-careers' );
		}
	}

	/**
	 * Print the redirect notice when this page has no apply form.
	 *
	 * A rejected post to a missing, draft, private, trashed, or
	 * password-protected job is sent to the home page. That page does not
	 * render the form, so without this the candidate sees an ordinary home
	 * page and no explanation.
	 *
	 * @return void
	 */
	public function render_standalone_notice() {
		if ( $this->notice_rendered ) {
			return;
		}

		$html = $this->notice();
		if ( '' === $html ) {
			return;
		}

		echo wp_kses_post( '<div class="vakanssi-apply-result">' . $html . '</div>' );
	}

	/**
	 * Build the post-submission notice from the redirect state.
	 *
	 * @return string
	 */
	private function notice() {
		if ( null === $this->notice_html ) {
			$this->notice_html = $this->build_notice();
		}

		return $this->notice_html;
	}

	/**
	 * Build the post-submission notice from the redirect state. Called once per
	 * request, through notice().
	 *
	 * @return string
	 */
	private function build_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- shows the requester's own redirect notice; the error branch consumes the single-use retry token's payload (consume_retry()) and deletes only the requester's own notice transient, keyed by their IP in notice_key(); the token is the credential.
		if ( isset( $_GET['vakanssi_applied'] ) ) {
			$this->notice_rendered = true;

			return '<div class="vakanssi-notice vakanssi-notice--success">'
				. esc_html__( 'Thank you, your application has been received.', 'vakanssi' ) . '</div>';
		}

		if ( isset( $_GET['vakanssi_apply_error'] ) ) {
			$retry = $this->consume_retry();
			if ( null !== $retry ) {
				$this->retry    = $retry['fields'];
				$this->is_retry = ! empty( $retry['fields'] );
				$message        = '' !== $retry['message'] ? $retry['message'] : __( 'Sorry, your application could not be submitted.', 'vakanssi' );
				// Drop the per-IP fallback copy so it can never resurface later.
				delete_transient( $this->notice_key() );
			} else {
				$stored  = get_transient( $this->notice_key() );
				$message = $stored ? (string) $stored : __( 'Sorry, your application could not be submitted.', 'vakanssi' );
				delete_transient( $this->notice_key() );
			}

			$this->notice_rendered = true;

			$html = '<div class="vakanssi-notice vakanssi-notice--error" role="alert"><p>' . esc_html( $message ) . '</p>';
			if ( $this->is_retry ) {
				// A browser will not let us refill a file input, so the one thing
				// the applicant must redo has to be said plainly — otherwise they
				// fix the named field, resubmit, and are rejected again for a
				// missing CV they believe is still attached.
				$html .= '<p>' . esc_html__( 'Your answers have been kept below. Please re-attach your CV; browsers clear file selections for security.', 'vakanssi' ) . '</p>';
			}

			return $html . '</div>';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return '';
	}

	/**
	 * Transient key carrying an error message across the redirect, per client.
	 *
	 * Legacy fallback only: it is keyed on the client IP alone, so two applicants
	 * behind one NAT overwrite each other's message. The primary path is
	 * {@see store_retry()}, whose random single-use token is per submission.
	 * Kept for failures that deliberately retain nothing (flood/spam rejections).
	 *
	 * @return string
	 */
	public function notice_key() {
		$ip = ClientIp::current();
		$ip = '' !== $ip ? $ip : 'unknown';

		return 'vakanssi_apply_notice_' . md5( $ip );
	}

	/**
	 * Stash a failed submission (message + the values to hand back) behind a
	 * random single-use token, and return the token for the redirect URL.
	 *
	 * Cache-safe by construction: nothing is keyed to the visitor, the token is
	 * unguessable, and the payload is deleted the first time it is read — so a
	 * page cache can never serve one applicant's data to another.
	 *
	 * Bounded per IP by a separate retry-STORAGE budget (see
	 * {@see retry_storage_over_limit()}) — deliberately not the same counter as
	 * the anti-flood attempt budget, which validation failures must never burn.
	 *
	 * @param string               $message Error message.
	 * @param array<string, mixed> $fields  Sanitised values to repopulate.
	 * @return string Token, or '' when it could not be stored (including when
	 *                the retry-storage budget for this IP is exhausted).
	 */
	public function store_retry( $message, array $fields ) {
		if ( $this->retry_storage_over_limit() ) {
			return '';
		}

		// Lowercase hex, deliberately: the token becomes part of a transient key,
		// and key lookups are case-SENSITIVE under a persistent object cache
		// (Redis/Memcached) while MySQL's options collation is case-insensitive.
		// A mixed-case token would work on a plain install and silently fail to
		// repopulate on a cached one. 16 random bytes = 128 bits.
		$token = bin2hex( random_bytes( 16 ) );
		$ok    = set_transient(
			self::RETRY_PREFIX . $token,
			array(
				'message' => (string) $message,
				'fields'  => $fields,
			),
			self::RETRY_TTL
		);

		return $ok ? $token : '';
	}

	/**
	 * Max retry-payload STORES allowed per IP within the window.
	 *
	 * This is deliberately a SEPARATE, higher-ceiling budget from
	 * {@see SpamGuard::attempt_limit()} — validation failures never burn that
	 * one, on purpose, so a fumbling real applicant is never locked out. But
	 * every failure also mints a fresh, unguessable transient regardless of
	 * outcome, and an attacker who harvests one valid time-trap token (which is
	 * multi-use and stays valid for about two days) can replay it indefinitely
	 * against a valid job id with an intentionally-invalid field, minting a
	 * transient every time with no PII cost to them — a wp_options/object-cache
	 * bloat DoS. This cap is comfortably above any honest correction sequence;
	 * once exceeded, {@see store_retry()} skips storing and the applicant falls
	 * back to the message-only notice instead of losing the ability to apply.
	 *
	 * @return int
	 */
	public function retry_storage_limit() {
		return (int) apply_filters( 'vakanssi/intake/retry_storage_limit', 20 );
	}

	/**
	 * Whether this IP has already stored at least {@see retry_storage_limit()}
	 * retry payloads within the current window.
	 *
	 * Uses the same atomic {@see RateCounter} SpamGuard's rate limiting relies
	 * on (a plain transient read-modify-write is not safe under a concurrent
	 * flood), sharing SpamGuard's window length so the two budgets reset in
	 * step without introducing a third filter for the window itself.
	 *
	 * @return bool
	 */
	private function retry_storage_over_limit() {
		$limit = $this->retry_storage_limit();
		if ( $limit <= 0 ) {
			return false;
		}

		$count = RateCounter::increment( $this->retry_storage_key(), $this->spam->rate_window() );

		return $count > $limit;
	}

	/**
	 * Counter key for the current client IP's retry-storage counter.
	 *
	 * @return string
	 */
	private function retry_storage_key() {
		$ip = ClientIp::current();
		$ip = '' !== $ip ? $ip : 'unknown';

		return 'intake_retry_' . md5( $ip );
	}

	/**
	 * Consume the retry payload named by `?vakanssi_retry=`, if any.
	 *
	 * @return array{message: string, fields: array<string, mixed>}|null
	 */
	private function consume_retry() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- consumes (reads once, then deletes) the payload the 32-hex single-use token names; the token is the credential.
		$token = isset( $_GET['vakanssi_retry'] ) ? sanitize_text_field( wp_unslash( $_GET['vakanssi_retry'] ) ) : '';
		// Exact shape only — never reshape an attacker-supplied token into a
		// lookup (sanitize_key() would also case-fold it, which breaks under an
		// object cache).
		if ( 32 !== strlen( $token ) || ! ctype_xdigit( $token ) ) {
			return null;
		}

		$key     = self::RETRY_PREFIX . $token;
		$payload = get_transient( $key );
		if ( ! is_array( $payload ) ) {
			return null;
		}
		delete_transient( $key ); // Single use.

		return array(
			'message' => isset( $payload['message'] ) ? (string) $payload['message'] : '',
			'fields'  => isset( $payload['fields'] ) && is_array( $payload['fields'] ) ? $payload['fields'] : array(),
		);
	}

	/**
	 * A retained scalar value for a field, or '' when there is none.
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	public function retry_value( $key ) {
		return isset( $this->retry[ $key ] ) && is_scalar( $this->retry[ $key ] )
			? (string) $this->retry[ $key ]
			: '';
	}

	/**
	 * All retained values, for extra-field renderers on the
	 * `vakanssi/intake/form_fields` seam.
	 *
	 * @return array<string, mixed>
	 */
	public function retry_values() {
		return $this->retry;
	}
}
