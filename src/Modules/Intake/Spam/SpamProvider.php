<?php
/**
 * Pluggable anti-spam challenge provider contract.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake\Spam;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contract every anti-spam challenge provider implements: {@see NullProvider}
 * and {@see TurnstileProvider} here, and any provider added through the
 * `vakanssi/intake/spam_providers` filter. {@see SpamProviderResolver} picks
 * the active provider from {@see AntispamSettings}, and the public intake form
 * talks to it only through this interface, so the form never depends on a
 * concrete vendor.
 *
 * The request array handed to {@see verify()} holds only the fields named by the
 * `vakanssi/intake/posted_fields` filter. A provider whose widget posts a token
 * names that field with a `request_field()` method callable from outside (a
 * declared public method, or one a `__call()` forwards) that returns it as a
 * non-empty string without throwing, as
 * {@see AbstractChallengeProvider} does (the resolver adds it while the provider
 * is the active, configured one), or names it on the filter itself. The method
 * is not declared here, because adding it would break providers written before
 * 0.37.6. With neither, the token is not in the array `verify()` receives.
 */
interface SpamProvider {

	/**
	 * Stable provider slug (e.g. `'turnstile'`). Stored in settings, so it must
	 * not change once shipped.
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Human-readable, translated label shown on the settings screen.
	 *
	 * @return string
	 */
	public function label();

	/**
	 * Whether this provider has the keys/config it needs to operate.
	 *
	 * @return bool
	 */
	public function is_configured();

	/**
	 * HTML to inject inside the public application form.
	 *
	 * @param int $post_id Job post id the form is rendered for.
	 * @return string
	 */
	public function render_field( $post_id );

	/**
	 * Register/enqueue the vendor script, if any. No-op for providers that need none.
	 *
	 * @return void
	 */
	public function enqueue();

	/**
	 * Read the challenge token from the submission and validate it.
	 *
	 * @param array<string, mixed> $request Sanitized values of the fields named by `vakanssi/intake/posted_fields`.
	 * @return true|\WP_Error True when the challenge passed, WP_Error otherwise.
	 */
	public function verify( array $request );

	/**
	 * Describe this provider's config inputs for the settings screen, e.g.:
	 *     array(
	 *         'label'  => 'Cloudflare Turnstile',
	 *         'fields' => array(
	 *             'site'   => array( 'label' => 'Site key', 'type' => 'text' ),
	 *             'secret' => array( 'label' => 'Secret key', 'type' => 'password' ),
	 *         ),
	 *     )
	 *
	 * @return array{label:string, fields:array<string, array{label:string, type:string}>}
	 */
	public function settings_fields();

	/**
	 * Sanitize this provider's own settings slice.
	 *
	 * @param array<string, mixed> $input Raw input for this provider's fields.
	 * @return array<string, string>
	 */
	public function sanitize_settings( array $input );
}
