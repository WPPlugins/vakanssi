<?php
/**
 * "Copy LinkedIn link" for a published job.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake;

use Vakanssi\Modules\Jobs\JobPostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gives staff the job's link with `utm_source=linkedin&utm_medium=social`
 * on it, so applicants who arrive through a LinkedIn post are stored with the
 * source `linkedin` ({@see LandingSource}). Offered as a row action on the
 * jobs list and in the Job details box (JobFields), and only for a job the
 * built-in form takes applications for right now: on any other job the tags
 * would reach no form, and the help line would not be true.
 */
final class LinkedInLink {

	const SCRIPT = 'vakanssi-linkedin-link';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'post_row_actions', array( $this, 'row_action' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * The job's tracked link.
	 *
	 * @param \WP_Post $post Job.
	 * @return string
	 */
	public static function url( \WP_Post $post ) {
		return add_query_arg(
			array(
				'utm_source' => 'linkedin',
				'utm_medium' => 'social',
			),
			get_permalink( $post )
		);
	}

	/**
	 * Whether the current user gets the control for this job.
	 *
	 * @param mixed $post Post.
	 * @return bool
	 */
	public static function available( $post ) {
		return $post instanceof \WP_Post
			&& JobPostType::POST_TYPE === $post->post_type
			&& 'publish' === $post->post_status
			&& current_user_can( 'edit_post', $post->ID )
			// Never for a password-protected job: core's password form
			// returns to the bare permalink, which drops the tags. Read the
			// password itself, not post_password_required(): that is false
			// once this browser holds the job's password cookie.
			&& '' === (string) $post->post_password
			&& null === CaptureService::job_closed( $post->ID );
	}

	/**
	 * The control: a link to the tracked URL that linkedin-link.js turns into
	 * a copy button.
	 *
	 * @param \WP_Post $post  Job.
	 * @param string   $class Extra class on the link.
	 * @return string
	 */
	public static function control( \WP_Post $post, $class = '' ) {
		return sprintf(
			'<a href="%1$s" class="%2$s" data-vakanssi-linkedin-link data-copied="%3$s" data-field-label="%4$s">%5$s</a>',
			esc_url( self::url( $post ) ),
			esc_attr( trim( 'vakanssi-linkedin-link ' . $class ) ),
			esc_attr__( 'Link copied', 'vakanssi' ),
			esc_attr__( 'LinkedIn link', 'vakanssi' ),
			esc_html__( 'Copy LinkedIn link', 'vakanssi' )
		);
	}

	/**
	 * Add the control to a published job's row actions.
	 *
	 * @param array<string, string> $actions Existing row actions.
	 * @param \WP_Post              $post    The row's post.
	 * @return array<string, string>
	 */
	public function row_action( $actions, $post ) {
		if ( ! self::available( $post ) ) {
			return $actions;
		}
		$actions['vakanssi_linkedin_link'] = self::control( $post );

		return $actions;
	}

	/**
	 * Load the script on the jobs list and the job editor.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue( $hook ) {
		if ( ! in_array( $hook, array( 'edit.php', 'post.php' ), true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || JobPostType::POST_TYPE !== $screen->post_type ) {
			return;
		}
		$file = VAKANSSI_PLUGIN_DIR . 'assets/js/linkedin-link.js';
		wp_enqueue_script(
			self::SCRIPT,
			VAKANSSI_PLUGIN_URL . 'assets/js/linkedin-link.js',
			array(),
			file_exists( $file ) ? (string) filemtime( $file ) : VAKANSSI_VERSION,
			true
		);
	}
}
