<?php
/**
 * Registers the shared brand design-token stylesheet.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the `vakanssi-tokens` style handle on admin and front-end requests.
 *
 * The sheet declares only CSS custom properties — the Vakanssi brand palette,
 * type stacks, and spacing/radius/elevation scales (assets/css/tokens.css). It
 * renders nothing by itself, so it is registered here but never enqueued:
 * surface stylesheets opt in by listing the handle as a dependency, which
 * keeps pages without Vakanssi UI free of extra requests while every new
 * surface converges on the one palette. See docs/design-tokens.md.
 */
final class DesignTokens {

	/**
	 * Style handle surfaces list as a dependency.
	 */
	const HANDLE = 'vakanssi-tokens';

	/**
	 * Hook registration on both asset hooks.
	 *
	 * Priority 1 so the handle exists before any module registers or enqueues
	 * its own styles at the default priority.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_style' ), 1 );
		add_action( 'admin_enqueue_scripts', array( $this, 'register_style' ), 1 );
	}

	/**
	 * Register (not enqueue) the token stylesheet.
	 *
	 * @return void
	 */
	public function register_style() {
		if ( wp_style_is( self::HANDLE, 'registered' ) ) {
			return;
		}

		$file = VAKANSSI_PLUGIN_DIR . 'assets/css/tokens.css';

		wp_register_style(
			self::HANDLE,
			VAKANSSI_PLUGIN_URL . 'assets/css/tokens.css',
			array(),
			file_exists( $file ) ? (string) filemtime( $file ) : VAKANSSI_VERSION
		);
	}
}
