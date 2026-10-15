<?php
/**
 * "None (baseline only)" anti-spam provider: the default.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake\Spam;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * No-op challenge provider. Applicants only pass through the baseline
 * honeypot/time-trap/rate-limit checks in {@see \Vakanssi\Modules\Intake\SpamGuard}
 * — no widget is rendered and no external verification call is made.
 */
final class NullProvider implements SpamProvider {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'none';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'None (baseline only)', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured() {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function render_field( $post_id ) {
		return '';
	}

	/**
	 * {@inheritDoc}
	 */
	public function enqueue() {
		// No vendor script for the null provider.
	}

	/**
	 * {@inheritDoc}
	 */
	public function verify( array $request ) {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function settings_fields() {
		return array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize_settings( array $input ) {
		return array();
	}
}
