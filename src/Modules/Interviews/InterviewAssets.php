<?php
/**
 * Interviews drawer-panel asset loader.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Interviews;

use Vakanssi\Modules\Pipeline\InboxPage;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues the build-free interviews island — ONLY on the Candidates screen (Board
 * or List; both host the same candidate drawer). The island registers a
 * `vakanssi.pipeline.drawer_panels` filter to add an "Interviews" panel to the
 * drawer: list existing interviews, schedule a fixed-time interview, cancel, and
 * reschedule.
 */
final class InterviewAssets {

	/**
	 * Enqueue on the Candidates screen (Board and List views alike — both open
	 * the same drawer).
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, InboxPage::SLUG ) ) {
			return;
		}

		wp_enqueue_script(
			'vakanssi-interviews',
			VAKANSSI_PLUGIN_URL . 'assets/js/interviews.js',
			array( 'vakanssi-pipeline', 'vakanssi-api', 'vakanssi-ui', 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n', 'wp-hooks' ),
			$this->version( 'assets/js/interviews.js' ),
			true
		);

		wp_enqueue_style(
			'vakanssi-interviews',
			VAKANSSI_PLUGIN_URL . 'assets/css/interviews.css',
			array( 'wp-components' ),
			$this->version( 'assets/css/interviews.css' )
		);

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'vakanssi-interviews', 'vakanssi', VAKANSSI_PLUGIN_DIR . 'languages' );
		}

		$settings = InterviewSettings::current();

		wp_localize_script(
			'vakanssi-interviews',
			'vakanssiInterviews',
			array(
				'canSchedule'  => current_user_can( Capabilities::SCHEDULE_INTERVIEW ),
				'canMove'      => current_user_can( Capabilities::MOVE_APPLICATION ),
				'defaults'     => array(
					'duration' => (int) $settings['duration'],
					'mode'     => (string) $settings['mode'],
				),
				// Plain text, like the interview titles the edit form is seeded
				// with (InterviewService's payload), so a stored title still
				// matches its type in the picker.
				'types'        => array_map( array( PlainText::class, 'from_html' ), array_values( $settings['types'] ) ),
				'modes'        => array_values( InterviewSettings::MODES ),
				'interviewers' => $this->interviewers(),
				'currentUser'  => get_current_user_id(),
				// No `tzOffset` here on purpose. The island used to convert the
				// picked time to a timestamp itself by subtracting
				// `get_option( 'gmt_offset' )`, which is the site's offset TODAY
				// and so was wrong for any interview on the other side of a
				// daylight-saving changeover. Times now travel as the typed
				// wall-clock string and PHP resolves them; shipping the offset
				// anyway would only invite that arithmetic back.
				'tz'           => wp_timezone_string(),
			)
		);
	}

	/**
	 * Users who can be interviewers (hiring roles), as `{id,name}` options.
	 *
	 * The role list lives in {@see InterviewerRoster::ROLES} — the same single
	 * source of truth the write-time/send-time roster guard uses — so this
	 * picker can never drift from what the guard actually accepts.
	 *
	 * @return array<int, array{id:int, name:string}>
	 */
	private function interviewers() {
		return InterviewerRoster::all();
	}

	/**
	 * Cache-busting asset version (file mtime, fallback plugin version).
	 *
	 * @param string $relative Path relative to the plugin dir.
	 * @return string
	 */
	private function version( $relative ) {
		$file = VAKANSSI_PLUGIN_DIR . $relative;

		return file_exists( $file ) ? (string) filemtime( $file ) : VAKANSSI_VERSION;
	}
}
