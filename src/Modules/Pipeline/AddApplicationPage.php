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
				<div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div>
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
								<select id="vak-add-job" name="job_id" required>
									<option value=""><?php esc_html_e( 'Select a job', 'vakanssi' ); ?></option>
									<?php foreach ( $jobs as $job ) : ?>
										<option value="<?php echo esc_attr( (string) $job->ID ); ?>"><?php echo esc_html( JobTitle::label( get_the_title( $job ) ) ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-first"><?php esc_html_e( 'First name', 'vakanssi' ); ?> <span class="description">*</span></label></th>
							<td><input type="text" id="vak-add-first" name="first_name" class="regular-text" required /></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-last"><?php esc_html_e( 'Last name', 'vakanssi' ); ?></label></th>
							<td><input type="text" id="vak-add-last" name="last_name" class="regular-text" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-email"><?php esc_html_e( 'Email', 'vakanssi' ); ?> <span class="description">*</span></label></th>
							<td><input type="email" id="vak-add-email" name="email" class="regular-text" required /></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-phone"><?php esc_html_e( 'Phone', 'vakanssi' ); ?></label></th>
							<td><input type="tel" id="vak-add-phone" name="phone" class="regular-text" dir="ltr" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-country"><?php esc_html_e( 'Country', 'vakanssi' ); ?></label></th>
							<td>
								<select id="vak-add-country" name="applicant_country">
									<option value=""><?php esc_html_e( 'None', 'vakanssi' ); ?></option>
									<?php foreach ( Iso::countries() as $code => $name ) : ?>
										<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-cv"><?php esc_html_e( 'CV / Résumé', 'vakanssi' ); ?></label></th>
							<td><input type="file" id="vak-add-cv" name="vakanssi_cv" accept=".pdf,.doc,.docx" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-cover"><?php esc_html_e( 'Cover letter', 'vakanssi' ); ?></label></th>
							<td><textarea id="vak-add-cover" name="cover_letter" rows="4" class="large-text"></textarea></td>
						</tr>
						<tr>
							<th scope="row"><label for="vak-add-source"><?php esc_html_e( 'Source', 'vakanssi' ); ?></label></th>
							<td>
								<?php // The name, not the stored key; handle() maps a name back to its key. ?>
								<input type="text" id="vak-add-source" name="source" class="regular-text" value="<?php echo esc_attr( ApplicationShape::source_field( 'manual' ) ); ?>" />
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
		if ( null === $email ) {
			$this->back_with_error( 'invalid_email' );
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
			$this->back_with_error( self::error_code( $result ) );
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
	 * Send the user back to the add form with an error code.
	 *
	 * @param string $code A code error_message() knows.
	 * @return void
	 */
	private function back_with_error( $code ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => InboxPage::SLUG,
					'vakanssi_add' => 1,
					'add_error'    => $code,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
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
