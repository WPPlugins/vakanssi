<?php
/**
 * Cloudflare Turnstile anti-spam challenge provider.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake\Spam;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CAPTCHA provider backed by Cloudflare Turnstile
 * ({@link https://developers.cloudflare.com/turnstile/}). Renders the widget
 * div, enqueues Cloudflare's vendor script, and verifies the client-side token
 * against Turnstile's siteverify endpoint via {@see Siteverify}.
 */
final class TurnstileProvider extends AbstractChallengeProvider {

	/**
	 * The POST field name Turnstile's widget injects into the enclosing form.
	 */
	const FIELD = 'cf-turnstile-response';

	/*
	 * Turnstile is not a CDN copy of a bundled asset: it is a third-party
	 * CAPTCHA service whose widget script and siteverify API can only be served
	 * from Cloudflare's own edge. Neither URL is contacted
	 * until the site owner saves a site key and secret (see
	 * SpamProviderResolver::enqueue() and render_field() below), and both are
	 * disclosed under "External services" in readme.txt.
	 */

	/**
	 * Cloudflare's siteverify endpoint.
	 */
	const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- third-party CAPTCHA service API, opt-in, disclosed in readme External services.

	/**
	 * Cloudflare's vendor script.
	 */
	const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- CAPTCHA widget must load from Cloudflare's edge, opt-in, disclosed in readme External services.

	/**
	 * Registered script handle.
	 */
	const SCRIPT_HANDLE = 'vakanssi-turnstile';

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'turnstile';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Cloudflare Turnstile', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function field() {
		return self::FIELD;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function verify_url() {
		return self::VERIFY_URL;
	}

	/**
	 * {@inheritDoc}
	 */
	public function widget_script() {
		return array(
			'src'    => self::SCRIPT_URL . '?render=explicit',
			'global' => 'turnstile',
			'mode'   => 'render',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function render_field( $post_id ) {
		if ( ! $this->is_configured() ) {
			return '';
		}

		// Turnstile auto-injects its own hidden `cf-turnstile-response` input into
		// the enclosing <form>, so no manual hidden field is needed here.
		//
		// appearance=interaction-only: the widget stays empty unless the visitor
		// actually has to click through, whatever mode the widget is set to in
		// the Cloudflare dashboard. Almost every applicant passes silently, so
		// almost no applicant sees a box on the form.
		// theme=light: the apply form is a light card in every theme; the
		// default "auto" follows the visitor's OS and drew a dark box on it.
		// language: the page's locale, not the visitor's browser (the default
		// "auto"), so an English page never gets a Hebrew widget.
		// error/unsupported callbacks: with interaction-only there is no box to
		// show a failure in, so a challenge that cannot run would otherwise
		// leave the applicant nothing to complete. assets/js/challenge.js puts
		// an inline notice by the submit button instead, and takes it away
		// again when a retry succeeds (the success callback).
		return sprintf(
			'<div class="cf-turnstile" data-vakanssi-challenge="turnstile" data-sitekey="%s" data-appearance="interaction-only" data-theme="light" data-language="%s" data-callback="vakanssiChallengeSolved" data-error-callback="vakanssiChallengeFailed" data-unsupported-callback="vakanssiChallengeFailed"></div>',
			esc_attr( $this->site() ),
			esc_attr( self::widget_language( determine_locale() ) )
		);
	}

	/**
	 * Map a WordPress locale to Turnstile's `data-language` value.
	 *
	 * Turnstile takes an ISO 639-1 code (`he`, `en`) or, for the languages it
	 * distinguishes by region, a hyphenated language-region pair (`zh-CN`,
	 * `zh-TW`). Everything else is sent as the bare language: a regional
	 * variant it does not know falls back to English, whereas the base code
	 * matches its catalogue.
	 *
	 * @param string $locale WordPress locale such as `he_IL` or `zh_TW`.
	 * @return string
	 */
	public static function widget_language( $locale ) {
		$locale = str_replace( '_', '-', strtolower( (string) $locale ) );
		if ( '' === $locale ) {
			return 'auto';
		}
		$parts = explode( '-', $locale );
		$lang  = $parts[0];
		if ( 'zh' === $lang && isset( $parts[1] ) ) {
			return 'zh-' . strtoupper( $parts[1] );
		}

		return $lang;
	}

	/**
	 * {@inheritDoc}
	 *
	 * NOTE: this is the first remote-CDN script enqueue in the codebase. That is
	 * intentional — Turnstile is a third-party challenge widget that must be
	 * served from Cloudflare's own edge (self-hosting it would break the
	 * challenge), so there is no local file to version/cache-bust, hence the
	 * `null` version.
	 */
	public function enqueue() {
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			self::SCRIPT_URL,
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- vendor CDN script; no local file to version.
			array(
				'strategy'  => 'defer',
				'in_footer' => false,
			)
		);
		self::enqueue_widget_glue();
	}

	/**
	 * {@inheritDoc}
	 */
	public function interpret( array $decoded ) {
		return ! empty( $decoded['success'] );
	}

	/**
	 * {@inheritDoc}
	 */
	public function requires_script() {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function privacy_text() {
		return $this->privacy_text_naming( __( 'Cloudflare Turnstile', 'vakanssi' ), 'Cloudflare' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function settings_fields() {
		return array(
			'label'  => __( 'Cloudflare Turnstile', 'vakanssi' ),
			'fields' => array(
				'site'   => array(
					'label' => __( 'Site key', 'vakanssi' ),
					'type'  => 'text',
				),
				'secret' => array(
					'label' => __( 'Secret key', 'vakanssi' ),
					'type'  => 'password',
				),
			),
		);
	}
}
