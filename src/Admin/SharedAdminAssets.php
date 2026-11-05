<?php
/**
 * Shared admin JS/CSS seam: `vakanssi.api` + `vakanssi.ui`.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Core\DesignTokens;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers (never enqueues) the two build-free modules every conflict-safe
 * admin island plugs into:
 *
 * - `vakanssi-api` (assets/js/api.js) — `window.vakanssi.api.request()`/`.raw()`,
 *   a thin `vakanssi/v1` REST wrapper that decorates a rejected fetch with
 *   `.conflict` (a 409 `vakanssi_conflict`) or `.sessionExpired` (an
 *   invalid/expired REST nonce) so every island handles both the same way
 *   instead of re-parsing `err.data` itself.
 * - `vakanssi-ui` (assets/js/ui.js + assets/css/ui.css) — the managed toast
 *   region, the inline conflict/notice `Banner`, and the branded
 *   confirmDialog/requestConfirm pair several islands used to copy-paste.
 *
 * Registration-only, at `admin_enqueue_scripts` PRIORITY 1, on every admin
 * screen — no per-screen `$hook` gate, since registering (unlike enqueuing)
 * adds no request to a screen that never opts in. Any later Assets class can
 * simply list `vakanssi-api`/`vakanssi-ui` as a script dependency and enqueue
 * as usual, without caring which module happened to boot first.
 *
 * Booted from {@see \Vakanssi\Modules\Core\CoreModule}.
 */
final class SharedAdminAssets {

	/**
	 * The REST-client script handle.
	 */
	const API_HANDLE = 'vakanssi-api';

	/**
	 * The shared UI (toast/banner/confirm) script + style handle.
	 */
	const UI_HANDLE = 'vakanssi-ui';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'register_assets' ), 1 );
	}

	/**
	 * Register the handles. Never enqueues.
	 *
	 * @return void
	 */
	public function register_assets() {
		wp_register_script(
			self::API_HANDLE,
			VAKANSSI_PLUGIN_URL . 'assets/js/api.js',
			array( 'wp-api-fetch' ),
			$this->version( 'assets/js/api.js' ),
			true
		);

		// The only data vakanssi.api needs: the REST root, a nonce, and the
		// user id (to tell a 409 caused by this same user elsewhere, in
		// another tab, window or device, from a teammate's). Every island's own localized object
		// (vakanssiPipeline, vakanssiNotes, …) keeps carrying its own
		// screen-specific data (capabilities, jobs list, …); this is
		// deliberately the smallest possible shared surface.
		wp_localize_script(
			self::API_HANDLE,
			'vakanssiApi',
			array(
				'restRoot'    => esc_url_raw( rest_url() ),
				'restNonce'   => wp_create_nonce( 'wp_rest' ),
				'currentUser' => get_current_user_id(),
			)
		);

		wp_register_script(
			self::UI_HANDLE,
			VAKANSSI_PLUGIN_URL . 'assets/js/ui.js',
			array( 'wp-element', 'wp-components', 'wp-i18n', 'wp-a11y' ),
			$this->version( 'assets/js/ui.js' ),
			true
		);

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( self::UI_HANDLE, 'vakanssi', VAKANSSI_PLUGIN_DIR . 'languages' );
		}

		wp_register_style(
			self::UI_HANDLE,
			VAKANSSI_PLUGIN_URL . 'assets/css/ui.css',
			array( 'wp-components', DesignTokens::HANDLE ),
			$this->version( 'assets/css/ui.css' )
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
