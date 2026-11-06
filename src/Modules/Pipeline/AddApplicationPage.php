<?php
/**
 * Manual "Add application" screen (Hiring → Add Application).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Modules\Intake\CaptureService;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\EmailInput;
use Vakanssi\Support\Iso;
use Vakanssi\Support\JobTitle;
use Vakanssi\Support\UploadedFile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets staff record a candidate who applied by email, was referred, or was
 * found some other way: the manual-entry path the Applications inbox lacked (its
 * empty state used to just point back at the public careers page). Reuses the
 * intake {@see CaptureService} (candidate dedup, secure CV storage, job-title
 * snapshot, retention), but suppresses the applicant confirmation email — the
 * candidate did not apply themselves.
 */
final class AddApplicationPage {

	const ACTION = 'vakanssi_add_application';

	/**
	 * Nonce action of the error redirect that hands a refused submission back
	 * ({@see back_with_error()}, {@see take_attempt()}).
	 */
	const RETRY_NONCE = 'vakanssi_add_application_retry';

	/**
	 * Hook registration.
	 *
	 * Note: no menu item — the entry point is an "Add application" button on the
	 * Applications screen (see InboxPage::render), which switches that screen
	 * into add mode and calls {@see render_body()}. Only the POST handler is
	 * hooked here.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Render the add form body (inside the Applications screen's wrap).
	 *
	 * @return void
	 */
	public function render_body() {
		if ( ! current_user_can( Capabilities::EDIT_APPLICATION ) ) {
			wp_die( esc_html__( 'You do not have permission to add applications.', 'vakanssi' ) );
		}

		// The handler's redirect carries an error CODE, never a message; it
		// selects one of the fixed messages in error_message(), and any other
		// value selects none. So a crafted link cannot put its own words in
		// the notice.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: the code only selects one of error_message()'s fixed messages; this request writes nothing.
		$error = isset( $_GET['add_error'] ) ? self::error_message( sanitize_key( wp_unslash( $_GET['add_error'] ) ) ) : '';
		$back  = add_query_arg( array( 'page' => InboxPage::SLUG ), admin_url( 'admin.php' ) );

		// What the recruiter typed, when the screen comes back with an error.
		$attempt = $this->take_attempt( '' !== $error );
		$typed   = $attempt['values'];
		// Each text field was kept HTML-encoded once (see handle()), so it is
		// printed through esc_attr(), which leaves those entities as they are:
		// the browser decodes them once and the field holds exactly what was
		// typed ("3 < 4", "&lt;", quotes), so the next save sanitises the
		// same text the first one did.
		$value = static function ( $key ) use ( $typed ) {
			return isset( $typed[ $key ] ) && is_scalar( $typed[ $key ] ) ? (string) $typed[ $key ] : '';
		};
		// The field the error is about: marked invalid and described by the
		// notice. Printed, not returned, as Add candidate prints its own.
		$invalid = static function ( $field ) use ( $error, $attempt ) {
			if ( '' !== $error && $field === $attempt['field'] ) {
				printf( ' aria-invalid="true" aria-describedby="%s"', esc_attr( 'vak-add-error' ) );
			}
		};

		$jobs = get_posts(
			array(
				'post_type'      => JobPostType::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded job list.
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		?>
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Add application', 'vakanssi' ); ?></h1>
			<a href="<?php echo esc_url( $back ); ?>" class="page-title-action"><?php esc_html_e( 'Back to applications', 'vakanssi' ); ?></a>
			<p class="description"><?php esc_html_e( 'Record a candidate who applied by email, was referred, or was sourced. They enter the pipeline like any applicant; they are not emailed automatically.', 'vakanssi' ); ?></p>
			<?php // Marker below the description: core hoists every notice to just after it. ?>
			<hr class="wp-header-end" />

			<?php if ( '' !== $error ) : ?>
				<div class="notice notice-error" id="vak-add-error"><p><?php echo esc_html( $error ); ?></p>
					<?php if ( $attempt['cv'] ) : ?>
						<p><?php esc_html_e( 'The CV you chose was not kept. Choose the file again before you save.', 'vakanssi' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( empty( $jobs ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Publish a job first; an application must belong to a published job.', 'vakanssi' ); ?></p></div>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="vakanssi-add-form">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<?php wp_nonce_field( self::ACTION ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="vak-add-job"><?php esc_html_e( 'Job', 'vakanssi' ); ?> <span class="description">*</span></label></th>
							<td>
								<select id="vak-add-job" name="job_id" required<?php $invalid( 'job_id' ); ?>>
									<option value=""><?php esc_html_e( 'Select a job', 'vakanssi' ); ?></option>
									<?php foreach ( $jobs as $job ) : ?>
										<option value="<?php echo esc_attr( (string) $job->ID ); ?>"<?php selected( $value( 'job_id' ), (string) $job->ID ); ?>><?php echo esc_html( JobTitle::label( get_the_title( $job ) ) ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-first"><?php esc_html_e( 'First name', 'vakanssi' ); ?> <span class="description">*</span></label></th>
							<td><input type="text" id="vak-add-first" name="first_name" class="regular-text" required value="<?php echo esc_attr( $value( 'first_name' ) ); ?>"<?php $invalid( 'first_name' ); ?> /></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-last"><?php esc_html_e( 'Last name', 'vakanssi' ); ?></label></th>
							<td><input type="text" id="vak-add-last" name="last_name" class="regular-text" value="<?php echo esc_attr( $value( 'last_name' ) ); ?>"<?php $invalid( 'last_name' ); ?> /></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-email"><?php esc_html_e( 'Email', 'vakanssi' ); ?> <span class="description">*</span></label></th>
							<td><input type="email" id="vak-add-email" name="email" class="regular-text" required value="<?php echo esc_attr( $value( 'email' ) ); ?>"<?php $invalid( 'email' ); ?> /></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-phone"><?php esc_html_e( 'Phone', 'vakanssi' ); ?></label></th>
							<td><input type="tel" id="vak-add-phone" name="phone" class="regular-text" dir="ltr" value="<?php echo esc_attr( $value( 'phone' ) ); ?>"<?php $invalid( 'phone' ); ?> /></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-country"><?php esc_html_e( 'Country', 'vakanssi' ); ?></label></th>
							<td>
								<select id="vak-add-country" name="applicant_country">
									<option value=""><?php esc_html_e( 'None', 'vakanssi' ); ?></option>
									<?php foreach ( Iso::countries() as $code => $name ) : ?>
										<option value="<?php echo esc_attr( $code ); ?>"<?php selected( $value( 'applicant_country' ), (string) $code ); ?>><?php echo esc_html( $name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-cv"><?php esc_html_e( 'CV / Résumé', 'vakanssi' ); ?></label></th>
							<td><input type="file" id="vak-add-cv" name="vakanssi_cv" accept=".pdf,.doc,.docx"<?php $invalid( 'cv' ); ?> /></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-cover"><?php esc_html_e( 'Cover letter', 'vakanssi' ); ?></label></th>
							<td><textarea id="vak-add-cover" name="cover_letter" rows="4" class="large-text"<?php $invalid( 'cover_letter' ); ?>><?php echo esc_attr( $value( 'cover_letter' ) ); ?></textarea></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-source"><?php esc_html_e( 'Source', 'vakanssi' ); ?></label></th>
							<td>
								<?php // The name, not the stored key; handle() maps a name back to its key. ?>
								<input type="text" id="vak-add-source" name="source" class="regular-text" value="<?php echo esc_attr( isset( $typed['source'] ) ? $value( 'source' ) : ApplicationShape::source_field( 'manual' ) ); ?>"<?php $invalid( 'source' ); ?> />
								<p class="description"><?php esc_html_e( 'Where this candidate came from (e.g. referral, email, LinkedIn).', 'vakanssi' ); ?></p>
							</td>
						</tr>
					</table>
					<p class="submit">
						<?php submit_button( __( 'Add application', 'vakanssi' ), 'primary', 'submit', false ); ?>
						<a href="<?php echo esc_url( $back ); ?>" class="button"><?php esc_html_e( 'Cancel', 'vakanssi' ); ?></a>
					</p>
				</form>
			<?php endif; ?>
		<?php
	}

	/**
	 * Handle the add POST.
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! current_user_can( Capabilities::EDIT_APPLICATION ) ) {
			wp_die( esc_html__( 'You do not have permission to add applications.', 'vakanssi' ) );
		}
		check_admin_referer( self::ACTION );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		// The field shows a source by name, so a known name (the untouched
		// "Added manually" included) is stored as its key, exactly as the
		// drawer's Edit details does; anything else as typed.
		$source = isset( $_POST['source'] ) ? ApplicationShape::source_from_input( sanitize_text_field( wp_unslash( $_POST['source'] ) ), 'manual' ) : '';

		// The email is read twice, through each of WordPress's two sanitisers,
		// and kept only when they agree. sanitize_email() strips invalid bytes
		// BEFORE validating, so a mangled unicode address (e.g.
		// 'daña@example.com') would otherwise turn into a different, valid one;
		// EmailInput::agreed_or_blank() returns null for it instead, as for
		// line breaks and `%xx` sequences. Blank is allowed, as it always was
		// here: staff may record a candidate without an email address.
		$email = '';
		if ( isset( $_POST['email'] ) && is_string( $_POST['email'] ) ) {
			$email = EmailInput::agreed_or_blank( sanitize_text_field( wp_unslash( $_POST['email'] ) ), sanitize_email( wp_unslash( $_POST['email'] ) ) );
		}

		$data = array(
			'job_id'            => isset( $_POST['job_id'] ) ? absint( wp_unslash( $_POST['job_id'] ) ) : 0,
			'first_name'        => isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '',
			'last_name'         => isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '',
			'email'             => $email,
			'phone'             => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
			'applicant_country' => isset( $_POST['applicant_country'] ) ? sanitize_text_field( wp_unslash( $_POST['applicant_country'] ) ) : '',
			'cover_letter'      => isset( $_POST['cover_letter'] ) ? sanitize_textarea_field( wp_unslash( $_POST['cover_letter'] ) ) : '',
			'source'            => '' !== trim( $source ) ? $source : 'manual',
			'consent'           => false,
		);

		// Every field as the recruiter typed it, for an error to hand back.
		// The text fields are kept as typed, HTML-encoded once
		// (FILTER_SANITIZE_SPECIAL_CHARS, with FILTER_FLAG_ENCODE_LOW said
		// out loud: & < > " ' and control characters become numeric
		// entities, nothing is removed), not as sanitised for
		// saving: the sanitisers write a "<" as "&lt;" and strip tags, so
		// handing that back showed different text, and a second save of it
		// stored something else than the first would have. The two lists
		// hand back sanitised values: they only select an option.
		$typed = array(
			'job_id'            => (string) $data['job_id'],
			'applicant_country' => $data['applicant_country'],
		);
		// One exception: esc_attr() prints the entity of a control character
		// other than tab, LF, CR and NUL as text ("&#1;"), so those are kept
		// as the characters. No "&#N;" here was typed: a typed "&" is "&#38;".
		$controls = array();
		foreach ( array_merge( range( 1, 8 ), array( 11, 12 ), range( 14, 31 ) ) as $n ) {
			$controls[ '&#' . $n . ';' ] = chr( $n );
		}
		foreach ( array( 'first_name', 'last_name', 'email', 'phone', 'cover_letter', 'source' ) as $key ) {
			$typed[ $key ] = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? strtr( self::valid_utf8( (string) filter_var( wp_unslash( $_POST[ $key ] ), FILTER_SANITIZE_SPECIAL_CHARS, FILTER_FLAG_ENCODE_LOW ) ), $controls ) : '';
		}
		// The CV's $_FILES leaves, read below the nonce check. The field is
		// optional: no file chosen, or a field posted as a list (no single
		// name, so UploadedFile returns null), means no CV.
		$cv = UploadedFile::normalise(
			array(
				'name'     => isset( $_FILES['vakanssi_cv']['name'] ) && is_string( $_FILES['vakanssi_cv']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['vakanssi_cv']['name'] ) ) : null,
				'type'     => isset( $_FILES['vakanssi_cv']['type'] ) ? sanitize_text_field( wp_unslash( $_FILES['vakanssi_cv']['type'] ) ) : '',
				'tmp_name' => isset( $_FILES['vakanssi_cv']['tmp_name'] ) && is_string( $_FILES['vakanssi_cv']['tmp_name'] ) ? sanitize_text_field( $_FILES['vakanssi_cv']['tmp_name'] ) : '',
				'error'    => isset( $_FILES['vakanssi_cv']['error'] ) ? (int) $_FILES['vakanssi_cv']['error'] : UPLOAD_ERR_NO_FILE,
				'size'     => isset( $_FILES['vakanssi_cv']['size'] ) ? (int) $_FILES['vakanssi_cv']['size'] : 0,
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( null !== $cv && '' === $cv['name'] ) {
			$cv = null; // No file was actually chosen for this optional field.
		}

		if ( null === $email ) {
			$this->back_with_error( 'invalid_email', $typed, null !== $cv );
		}

		// The job, then the field lengths, as capture() checks them first, so
		// the screen names the same problem 1.3.10 named (a closed job, a
		// field over its limit) before the phone rule below.
		$refused = CaptureService::job_closed( $data['job_id'], false );
		if ( null === $refused ) {
			$refused = CaptureService::over_length( $data );
		}
		if ( $refused ) {
			$this->back_with_error( self::error_code( $refused ), $typed, null !== $cv );
		}

		// The apply form's phone rule and message, as the drawer, the profile
		// and Add candidate use them. capture() would otherwise store what is
		// left after dropping what the rule refuses ("050 123 4567 ext 12"
		// became "050 123 4567 12").
		$phone = CaptureService::checked_phone( $data['phone'] );
		if ( is_wp_error( $phone ) ) {
			$this->back_with_error( 'vakanssi_invalid_phone', $typed, null !== $cv );
		}
		$data['phone'] = $phone;

		// Staff-created: don't email the candidate a "thanks for applying".
		//
		// `false` for $native opts this capability-gated screen out of the two
		// gates that belong to the public endpoint alone (the
		// `vakanssi/intake/enabled` master switch and a job's external apply
		// URL). A recruiter logging a CV that arrived by email must still be
		// able to do so for a job whose candidates apply through an external
		// ATS, or on a site that runs with the public form switched off. The
		// published-job and closing-date gates still apply here, unchanged.
		add_filter( 'vakanssi/email/notify_applicant', '__return_false' );
		$result = ( new CaptureService() )->capture( $data, $cv, false );
		remove_filter( 'vakanssi/email/notify_applicant', '__return_false' );

		if ( is_wp_error( $result ) ) {
			$this->back_with_error( self::error_code( $result ), $typed, null !== $cv );
		}

		// Land on the new application's drawer (board deep link).
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => InboxPage::SLUG,
					'view' => 'board',
					'open' => (int) $result,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Send the user back to the add form with an error code, and with what
	 * they typed.
	 *
	 * The typed values are a real person's name, email and phone, so they
	 * never go in the URL (browser history, referrers, access logs): they wait
	 * in this user's transient with a one-shot token, and the redirect
	 * carries the token, as Add candidate keeps its form. A CV cannot be kept across a
	 * redirect: the browser sends a file only with the request it was chosen
	 * for, so the screen says to choose it again.
	 *
	 * @param string                $code  A code error_message() knows.
	 * @param array<string, string> $typed The fields as typed, or none.
	 * @param bool                  $cv    Whether a CV file was chosen.
	 * @return void
	 */
	private function back_with_error( $code, array $typed = array(), $cv = false ) {
		$args = array(
			'page'         => InboxPage::SLUG,
			'vakanssi_add' => 1,
			'add_error'    => $code,
		);
		if ( $typed ) {
			$args['hp_retry'] = $this->stash_attempt( $typed, self::error_field( $code ), $cv );
			$args['_wpnonce'] = wp_create_nonce( self::RETRY_NONCE );
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The form field an error code is about, or '' when it is about none.
	 * Every code error_message() knows is either here or, with the reason,
	 * on tests/Unit/StaffFormFieldErrorsTest.php's list of errors that are
	 * about no field; the test fails on a code that is on neither.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	private static function error_field( $code ) {
		if ( 'invalid_email' === $code ) {
			return 'email';
		}
		// The job chosen takes no applications (closed, gone, a sample, or
		// behind a password): another job is the fix.
		if ( in_array( $code, array( 'vakanssi_invalid_job', 'vakanssi_job_password', 'vakanssi_job_closed', 'vakanssi_sample_job' ), true ) ) {
			return 'job_id';
		}
		if ( 'vakanssi_invalid_phone' === $code ) {
			return 'phone';
		}
		// A field over its limit, when this form has that field (capture()
		// measures a location too, which this form never sends).
		if ( 0 === strpos( $code, 'too_long_' ) ) {
			$field = substr( $code, strlen( 'too_long_' ) );
			return in_array( $field, array( 'first_name', 'last_name', 'email', 'phone', 'cover_letter', 'source' ), true ) ? $field : '';
		}
		// The file the recruiter chose was refused (not the server's storage).
		$file_codes = array( 'vakanssi_no_file', 'vakanssi_upload_error', 'vakanssi_file_size', 'vakanssi_file_type', 'vakanssi_file_content', 'vakanssi_file_rejected' );
		return in_array( $code, $file_codes, true ) ? 'cv' : '';
	}

	/**
	 * A typed value with each invalid UTF-8 sequence replaced by U+FFFD, and
	 * a valid one unchanged. One bad sequence otherwise made the database
	 * refuse the whole stash, so every field came back empty.
	 *
	 * @param string $text As posted.
	 * @return string
	 */
	private static function valid_utf8( $text ) {
		return htmlspecialchars_decode( htmlspecialchars( (string) $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ), ENT_NOQUOTES );
	}

	/**
	 * Transient key for this user's refused submission. One per user: a new
	 * refusal replaces the last, and opening the form without its link
	 * deletes it. An abandoned one still waits up to 10 minutes, then for
	 * WordPress's daily expired-transient cleanup, unless the same user opens
	 * the form again first.
	 *
	 * @return string
	 */
	private static function stash_key() {
		return 'vakanssi_add_application_' . get_current_user_id();
	}

	/**
	 * Keep a refused submission so the form comes back filled in. Bound to
	 * this submission's token and this user, so a second failure in another
	 * tab, or another person on a shared login, never gets these values.
	 *
	 * @param array<string, string> $typed The fields as typed.
	 * @param string                $field The field the error is about, or ''.
	 * @param bool                  $cv    Whether a CV file was chosen.
	 * @return string The token, for the redirect.
	 */
	private function stash_attempt( array $typed, $field, $cv ) {
		$token = wp_generate_password( 12, false, false );
		set_transient(
			self::stash_key(),
			array(
				'token'  => $token,
				'values' => $typed,
				'field'  => (string) $field,
				'cv'     => (bool) $cv,
			),
			10 * MINUTE_IN_SECONDS
		);

		return $token;
	}

	/**
	 * Nothing typed: the form as it first opens.
	 *
	 * @return array{values: array<string, string>, field: string, cv: bool}
	 */
	private static function empty_attempt() {
		return array(
			'values' => array(),
			'field'  => '',
			'cv'     => false,
		);
	}

	/**
	 * Return and delete this user's kept submission when the redirect names
	 * it. Read once, so a reload shows an empty form rather than the old
	 * attempt. Opened without a token (or its nonce), the form deletes it
	 * unread; a link with another token (an older refusal's redirect landing
	 * late) leaves it for its own redirect. The redirect carries its own
	 * nonce, and the token must match the one kept under the current user's
	 * id, so a link someone else made reaches nothing.
	 *
	 * @param bool $wanted Whether the screen shows an error to hand back for.
	 * @return array{values: array<string, string>, field: string, cv: bool}
	 */
	private function take_attempt( $wanted ) {
		$stash = get_transient( self::stash_key() );
		if ( false === $stash ) {
			return self::empty_attempt();
		}

		$token = $wanted ? self::retry_token() : '';
		$kept  = is_array( $stash ) && isset( $stash['token'] ) ? (string) $stash['token'] : '';
		if ( '' !== $token && '' !== $kept && ! hash_equals( $kept, $token ) ) {
			return self::empty_attempt(); // Another refusal's link: leave this one for its own.
		}
		delete_transient( self::stash_key() );
		if ( '' === $token || '' === $kept ) {
			return self::empty_attempt();
		}

		return array(
			'values' => isset( $stash['values'] ) && is_array( $stash['values'] ) ? $stash['values'] : array(),
			'field'  => isset( $stash['field'] ) ? (string) $stash['field'] : '',
			'cv'     => ! empty( $stash['cv'] ),
		);
	}

	/**
	 * The token the error redirect carries, or '' without one or its nonce.
	 *
	 * @return string
	 */
	private static function retry_token() {
		$retry_nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$retry_valid = wp_verify_nonce( $retry_nonce, self::RETRY_NONCE );
		if ( ! $retry_valid ) {
			return '';
		}

		// sanitize_text_field() keeps case (sanitize_key() would lowercase a
		// mixed-case token, which then never matches); the allowlist then
		// narrows it to the token's own alphabet and length.
		$raw = isset( $_GET['hp_retry'] ) ? sanitize_text_field( wp_unslash( $_GET['hp_retry'] ) ) : '';

		return substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', $raw ), 0, 12 );
	}

	/**
	 * The redirect code for an error capture() returned.
	 *
	 * A known code travels as itself (a field that is too long as
	 * `too_long_<field>`). A third-party `vakanssi/storage/validate_file`
	 * veto keeps its own code first but carries `vakanssi_file_rejected`
	 * behind it (ProtectedStorage adds it), so it travels as that code and
	 * the screen says the file was refused; the veto's own message is not
	 * shown here. Anything else travels as the generic `save_failed`.
	 *
	 * @param \WP_Error $error The capture error.
	 * @return string
	 */
	public static function error_code( \WP_Error $error ) {
		$code = (string) $error->get_error_code();
		if ( 'vakanssi_field_too_long' === $code ) {
			$data = $error->get_error_data();
			$code = 'too_long_' . ( is_array( $data ) && isset( $data['field'] ) ? (string) $data['field'] : '' );
		}

		if ( '' !== self::error_message( $code ) ) {
			return $code;
		}

		return in_array( 'vakanssi_file_rejected', $error->get_error_codes(), true ) ? 'vakanssi_file_rejected' : 'save_failed';
	}

	/**
	 * The fixed message for an error code, or '' for a code this screen does
	 * not know (nothing is shown then).
	 *
	 * The capture messages repeat, word for word, the ones CaptureService and
	 * ProtectedStorage return for the same codes, so staff read what they read
	 * before the redirect carried codes. The exception is a phone number or
	 * source that is too long, which reads the staff sentence
	 * {@see CandidateRepository::too_long_message()} gives.
	 *
	 * @param string $code Error code from the redirect.
	 * @return string
	 */
	private static function error_message( $code ) {
		if ( 0 === strpos( $code, 'too_long_' ) ) {
			// The phone and source limits speak to staff and name the limit;
			// the other fields keep the form's own sentence.
			$field = substr( $code, strlen( 'too_long_' ) );
			$staff = CandidateRepository::too_long_message( $field );

			return '' !== $staff ? $staff : CaptureService::too_long_message( $field );
		}

		$closed    = __( 'This position is no longer accepting applications.', 'vakanssi' );
		$not_saved = __( 'We could not save your application. Please try again.', 'vakanssi' );
		$messages  = array(
			'invalid_email'          => __( 'Please enter a valid email address.', 'vakanssi' ),
			'vakanssi_invalid_phone' => CaptureService::phone_message(),
			'vakanssi_invalid_job'   => $closed,
			'vakanssi_job_password'  => $closed,
			'vakanssi_job_closed'    => $closed,
			'vakanssi_sample_job'    => $closed,
			'vakanssi_no_file'       => __( 'No file was uploaded.', 'vakanssi' ),
			'vakanssi_upload_error'  => __( 'The file failed to upload. Please try again.', 'vakanssi' ),
			'vakanssi_file_size'     => __( 'The file is empty or larger than the allowed size.', 'vakanssi' ),
			'vakanssi_file_type'     => __( 'Only PDF and Word documents are accepted.', 'vakanssi' ),
			'vakanssi_file_content'  => __( 'The file content does not match an accepted document type.', 'vakanssi' ),
			'vakanssi_file_rejected' => __( 'This file was rejected by an additional security check.', 'vakanssi' ),
			'vakanssi_storage'       => __( 'The upload directory is not writable.', 'vakanssi' ),
			'vakanssi_move'          => __( 'The file could not be stored.', 'vakanssi' ),
			'vakanssi_candidate'     => __( 'We could not save your details. Please try again.', 'vakanssi' ),
			'vakanssi_application'   => $not_saved,
			'vakanssi_file'          => $not_saved,
			'save_failed'            => $not_saved,
		);

		return isset( $messages[ $code ] ) ? $messages[ $code ] : '';
	}
}
