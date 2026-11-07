<?php
/**
 * A one-line request for a wordpress.org review, once the plugin is in use.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks a settings manager, on Vakanssi's own screens only, to leave a review.
 *
 * Shown once the plugin has been installed for {@see MIN_AGE} and has done real
 * work here: a hire, or {@see MIN_APPLICATIONS} applications. Sample content
 * does not count. "Leave a review" and "Don't ask again" stop it for good,
 * "Maybe later" puts it off for {@see SNOOZE_SECONDS}. The choice is per user,
 * not per site: one person writes one review. Without JavaScript the review
 * link only opens wordpress.org, and the other two links record the answer.
 */
final class ReviewPrompt {

	/**
	 * admin-post and wp_ajax action, and the nonce action.
	 */
	const ACTION = 'vakanssi_review_prompt';

	/**
	 * User meta: array( 'choice' => reviewed|never|later, 'at' => timestamp ).
	 */
	const META = 'vakanssi_review_prompt';

	/**
	 * Where a review is written.
	 */
	const REVIEW_URL = 'https://wordpress.org/support/plugin/vakanssi/reviews/#new-post';

	const MIN_AGE          = 14 * DAY_IN_SECONDS;
	const MIN_APPLICATIONS = 5;
	const SNOOZE_SECONDS   = 30 * DAY_IN_SECONDS;

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		// Late, so every warning that needs action prints above a request for a favour.
		add_action( 'admin_notices', array( $this, 'render' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Print the request when it is due for this user on this screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, Admin::MENU_SLUG ) ) {
			return;
		}

		if ( ! self::is_due( get_current_user_id() ) || ! self::in_use() ) {
			return;
		}

		// Each link carries the nonce-checked URL that records its answer. The
		// review link itself goes straight to wordpress.org in a new tab; with
		// JS the answer is recorded in place and the notice hides. Without JS
		// the other two links record it through admin-post and come back here.
		printf(
			'<div class="notice notice-info" id="vakanssi-review-prompt"><p>%1$s</p><p style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;"><a class="button button-primary" href="%2$s" target="_blank" rel="noopener noreferrer" data-record="%3$s">%4$s%9$s</a> <a class="button" href="%5$s" data-record="%5$s">%6$s</a> <a class="button-link" href="%7$s" data-record="%7$s">%8$s</a></p></div>',
			esc_html__( 'Is Vakanssi helping you hire? If so, a short review on WordPress.org helps other people find it.', 'vakanssi' ),
			esc_url( self::REVIEW_URL ),
			esc_url( self::action_url( 'reviewed' ) ),
			esc_html__( 'Leave a review', 'vakanssi' ),
			esc_url( self::action_url( 'later' ) ),
			esc_html__( 'Maybe later', 'vakanssi' ),
			esc_url( self::action_url( 'never' ) ),
			esc_html__( "Don't ask again", 'vakanssi' ),
			wp_kses( Admin::new_tab_hint(), array( 'span' => array( 'class' => true ) ) )
		);

		$script = 'assets/js/review-prompt.js';
		if ( file_exists( VAKANSSI_PLUGIN_DIR . $script ) ) {
			wp_enqueue_script( 'vakanssi-review-prompt', VAKANSSI_PLUGIN_URL . $script, array(), (string) filemtime( VAKANSSI_PLUGIN_DIR . $script ), true );
			wp_localize_script( 'vakanssi-review-prompt', 'vakanssiReviewPrompt', array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ) ) );
		}
	}

	/**
	 * The nonce-checked admin-post URL that records a choice.
	 *
	 * @param string $choice reviewed|later|never.
	 * @return string
	 */
	public static function action_url( $choice ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'choice' => $choice,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * admin-post and wp_ajax handler: record the choice; admin-post then returns
	 * to the screen it came from.
	 *
	 * @return void
	 */
	public function handle() {
		$ajax = wp_doing_ajax();
		if ( $ajax ) {
			check_ajax_referer( self::ACTION );
		} else {
			check_admin_referer( self::ACTION );
		}
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$choice = isset( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : '';
		if ( in_array( $choice, array( 'reviewed', 'later', 'never' ), true ) ) {
			update_user_meta(
				get_current_user_id(),
				self::META,
				array(
					'choice' => $choice,
					'at'     => time(),
				)
			);
		}

		if ( $ajax ) {
			wp_send_json_success();
		}

		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url( 'admin.php?page=' . Admin::MENU_SLUG ) );
		exit;
	}

	/**
	 * Whether this user has not answered, or snoozed long enough ago.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public static function is_due( $user_id ) {
		$state = get_user_meta( (int) $user_id, self::META, true );
		if ( ! is_array( $state ) || ! isset( $state['choice'] ) ) {
			return true;
		}

		return 'later' === $state['choice'] && (int) ( isset( $state['at'] ) ? $state['at'] : 0 ) + self::SNOOZE_SECONDS <= time();
	}

	/**
	 * Whether the plugin is in real use here: installed {@see MIN_AGE} ago, and
	 * a hire or {@see MIN_APPLICATIONS} applications that are not sample content.
	 *
	 * @return bool
	 */
	public static function in_use() {
		// `installed_at` is a GMT `Y-m-d H:i:s` string set once by
		// Activator::provision(), which Plugin also runs on init wherever the
		// stamp is missing, so an install from before the stamp counts from its
		// first request on a version that sets it. An empty or unreadable
		// stamp never qualifies.
		$installed = (string) vakanssi_option( 'installed_at', '' );
		$stamp     = '' === $installed ? false : strtotime( $installed . ' UTC' );
		if ( false === $stamp || $stamp > time() - self::MIN_AGE ) {
			return false;
		}

		global $wpdb;
		$apps = vakanssi_table( 'applications' );
		$meta = vakanssi_table( 'application_meta' );

		// Both reads stop at the first rows they need, so neither scans a large table.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables; no WordPress API reads them, and the answer must be fresh.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM (SELECT 1 FROM %i a WHERE NOT EXISTS (SELECT 1 FROM %i m WHERE m.application_id = a.id AND m.meta_key = %s) LIMIT %d) t',
				$apps,
				$meta,
				SampleContent::APP_FLAG,
				self::MIN_APPLICATIONS
			)
		);
		if ( $count >= self::MIN_APPLICATIONS ) {
			return true;
		}

		$hired = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i a WHERE a.status = 'hired' AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.application_id = a.id AND m.meta_key = %s) LIMIT 1",
				$apps,
				$meta,
				SampleContent::APP_FLAG
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return null !== $hired;
	}
}
