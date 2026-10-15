<?php
/**
 * Notes drawer-panel asset loader.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Notes;

use Vakanssi\Modules\Pipeline\InboxPage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues the build-free notes island — ONLY on the Candidates screen (Board or
 * List; both host the same candidate drawer). The island registers a
 * `vakanssi.pipeline.drawer_panels` filter to add a "Notes" panel to the
 * candidate drawer: the note thread plus a composer.
 */
final class NotesAssets {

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
			'vakanssi-notes',
			VAKANSSI_PLUGIN_URL . 'assets/js/notes.js',
			array( 'vakanssi-pipeline', 'vakanssi-api', 'vakanssi-ui', 'wp-element', 'wp-hooks', 'wp-api-fetch', 'wp-i18n' ),
			$this->version( 'assets/js/notes.js' ),
			true
		);

		wp_enqueue_style(
			'vakanssi-notes',
			VAKANSSI_PLUGIN_URL . 'assets/css/notes.css',
			array(),
			$this->version( 'assets/css/notes.css' )
		);

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'vakanssi-notes', 'vakanssi', VAKANSSI_PLUGIN_DIR . 'languages' );
		}

		wp_localize_script(
			'vakanssi-notes',
			'vakanssiNotes',
			array(
				'currentUser'    => get_current_user_id(),
				// Moderators (delete-application rights) may remove others' notes.
				'canModerate'    => current_user_can( \Vakanssi\Security\Capabilities::DELETE_APPLICATION ),
				// Posting a note needs the collaborate capability; hide the composer without it.
				'canCollaborate' => current_user_can( \Vakanssi\Security\Capabilities::COLLABORATE ),
			)
		);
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
