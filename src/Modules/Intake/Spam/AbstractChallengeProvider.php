<?php
/**
 * Shared base for widget + siteverify + fail-open CAPTCHA providers.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake\Spam;

use Vakanssi\Support\ClientIp;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Extracted from {@see TurnstileProvider}: the "render a widget, verify the
 * client token against a siteverify endpoint, fail open on transport errors"
 * flow every challenge provider shares. Subclasses only supply the
 * widget-specific bits (field name, endpoint, markup, script, response
 * interpretation) via late static binding.
 */
abstract class AbstractChallengeProvider implements SpamProvider {

	/**
	 * Handle of the shared widget glue ({@see self::enqueue_widget_glue()}).
	 */
	const GLUE_HANDLE = 'vakanssi-challenge';

	/**
	 * This provider's settings slice (site/secret/… keys).
	 *
	 * @var array<string, mixed>
	 */
	protected $config;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $config This provider's settings slice ({@see AntispamSettings::for_provider()}).
	 */
	public function __construct( array $config = array() ) {
		$this->config = $config;
	}

	/**
	 * The POST field name the widget populates.
	 *
	 * @return string
	 */
	abstract protected function field();

	/**
	 * The request field this provider's widget posts its token in.
	 *
	 * @return string
	 */
	public function request_field() {
		return $this->field();
	}

	/**
	 * The siteverify endpoint.
	 *
	 * @return string
	 */
	abstract protected function verify_url();

	/**
	 * Pure interpretation of a decoded siteverify response. WP-free unit-tested seam.
	 *
	 * @param array<string, mixed> $decoded Decoded siteverify JSON.
	 * @return bool
	 */
	abstract public function interpret( array $decoded );

	/**
	 * The configured site (public) key.
	 *
	 * @return string
	 */
	protected function site() {
		return isset( $this->config['site'] ) ? (string) $this->config['site'] : '';
	}

	/**
	 * The configured secret key.
	 *
	 * @return string
	 */
	protected function secret() {
		return isset( $this->config['secret'] ) ? (string) $this->config['secret'] : '';
	}

	/**
	 * How the settings key-tester loads and drives this provider's widget.
	 *
	 * Declared here rather than on {@see SpamProvider} so a third-party provider
	 * written against the published interface keeps working; the resolver calls
	 * it through {@see SpamProviderResolver::call_optional()}. An empty array
	 * means "no key tester" (the settings screen then shows no Test button),
	 * which is the right answer for a provider with no browser widget.
	 *
	 * The descriptor is what lets settings-antispam.js stay vendor-agnostic: it
	 * never names a provider, it loads `src`, finds the vendor API at
	 * `window[global]` and drives it in the shape `mode` names. `render`:
	 * `global.render( mount, { sitekey, callback, 'error-callback',
	 * 'expired-callback' } )` plus `global.remove( id )`.
	 *
	 * @return array{}|array{src: string, global: string, mode: string}
	 */
	public function widget_script() {
		return array();
	}

	/**
	 * The site (public) key, for callers that must render a widget with it.
	 *
	 * Public because the settings screen renders a live challenge to test the
	 * keys, and needs the same value the front-end widget uses. Deliberately
	 * only the SITE key — it is public by design and already appears in the
	 * page source of every job listing. There is no counterpart for the secret.
	 *
	 * @return string
	 */
	public function site_key() {
		return $this->site();
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured() {
		return '' !== $this->site() && '' !== $this->secret();
	}

	/**
	 * {@inheritDoc}
	 */
	public function verify( array $request ) {
		$field = $this->field();
		$token = isset( $request[ $field ] ) ? (string) $request[ $field ] : '';

		if ( '' === $token ) {
			// No token reaches us both when a visible checkbox was left unticked
			// and when the challenge never ran at all (scripts off, the vendor
			// script blocked, a browser the provider does not support), and the
			// server cannot tell those apart. The message covers both, so an
			// applicant with no checkbox on screen is not told to tick one.
			return new \WP_Error( 'vakanssi_captcha_missing', self::missing_token_message() );
		}

		$result = Siteverify::post( $this->verify_url(), $this->secret(), $token, $this->remote_ip() );

		if ( is_wp_error( $result ) ) {
			/**
			 * Whether to treat a siteverify transport failure (network error,
			 * timeout, malformed response) as a pass. Defaults to true —
			 * "fail open" — so a provider outage never blocks a real applicant;
			 * the honeypot/time-trap/rate-limit baseline in
			 * {@see \Vakanssi\Modules\Intake\SpamGuard} still applied earlier in
			 * the pipeline.
			 *
			 * @param bool      $fail_open Default from the Anti-spam setting (true).
			 * @param \WP_Error $result    The transport/parse error.
			 */
			$default = (bool) ( AntispamSettings::current()['fail_open'] ?? true );

			try {
				$open = (bool) apply_filters( 'vakanssi/antispam/fail_open', $default, $result );
			} catch ( \Throwable $e ) {
				// A broken callback must not decide this by crashing, and must
				// not be logged as a fault of this provider: the resolver would
				// otherwise catch it one frame up and blame the challenge.
				SpamProviderResolver::log_provider_fault( 'vakanssi/antispam/fail_open', 'callback', $e );
				$open = false;
			}

			if ( $open ) {
				return true;
			}

			// Fail closed, but do NOT hand the raw transport error to the
			// applicant: $result carries strings like "cURL error 28: Operation
			// timed out after 5001 milliseconds", which mean nothing to a
			// candidate and disclose the site's outbound plumbing to an
			// anonymous visitor. The detail stays available to the operator
			// through the filter above, which receives the original WP_Error.
			return new \WP_Error(
				'vakanssi_captcha_unavailable',
				__( 'We could not check the anti-spam challenge just now. Please try again in a moment.', 'vakanssi' )
			);
		}

		if ( $this->interpret( $result ) ) {
			return true;
		}

		return new \WP_Error( 'vakanssi_captcha_failed', __( 'Anti-spam verification failed. Please try again.', 'vakanssi' ) );
	}

	/**
	 * What an applicant is told when the form arrived without a challenge token.
	 *
	 * @return string
	 */
	public static function missing_token_message() {
		return __( 'The anti-spam check did not finish. If you see an anti-spam box near the submit button (not the consent checkbox), complete it; if not, the check could not run in this browser, so allow scripts for this site, turn off your content blocker or try another browser.', 'vakanssi' );
	}

	/**
	 * Enqueue the shared apply-form glue for a widget the vendor renders itself.
	 *
	 * Widgets that render from `data-*` attributes (Turnstile does) call back
	 * by global function name. assets/js/challenge.js defines those callbacks: an
	 * error or unsupported browser shows an inline notice instead of an empty
	 * box, and a widget marked `data-vakanssi-compact-below` switches to the
	 * compact size when its column is narrower than that many pixels. It is a
	 * plain footer script on purpose: it runs as the parser reaches the footer,
	 * after the widget markup and before any deferred vendor script runs.
	 *
	 * @return void
	 */
	protected static function enqueue_widget_glue() {
		wp_enqueue_script(
			self::GLUE_HANDLE,
			VAKANSSI_PLUGIN_URL . 'assets/js/challenge.js',
			array(),
			VAKANSSI_VERSION,
			true
		);
		// The data is added once: a second call in the same request (a
		// subclass that enqueues twice, two provider instances) must not
		// print the object twice.
		if ( ! wp_scripts()->get_data( self::GLUE_HANDLE, 'data' ) ) {
			wp_localize_script(
				self::GLUE_HANDLE,
				'vakanssiChallenge',
				array(
					'i18n' => array(
						'failed' => __( 'The anti-spam check could not run in this browser. Turn off any content blocker for this site or try another browser, then submit again.', 'vakanssi' ),
					),
				)
			);
		}
	}

	/**
	 * Whether the challenge needs JavaScript in the applicant's browser.
	 *
	 * Optional ({@see SpamProviderResolver::render_field()} prints its "needs
	 * JavaScript" line only on true). False here, so a third-party subclass
	 * gets no line unless it says so; the bundled providers return true.
	 *
	 * @return bool
	 */
	public function requires_script() {
		return false;
	}

	/**
	 * Suggested privacy-policy text for this provider, or '' for none.
	 *
	 * Optional ({@see SpamProviderResolver::privacy_policy_content()} reads it
	 * through call_optional()). The bundled providers name themselves through
	 * {@see self::privacy_text_naming()}; a provider that says nothing adds
	 * nothing to the site's Policy Guide.
	 *
	 * @return string
	 */
	public function privacy_text() {
		return '';
	}

	/**
	 * The shared privacy-policy paragraph, naming one service and who runs it.
	 *
	 * Every claim in it is what this class does: the browser loads the
	 * vendor's challenge, and {@see Siteverify::post()} sends only the secret,
	 * the challenge token and the visitor's IP address.
	 *
	 * @param string $service  Service name, e.g. "Cloudflare Turnstile".
	 * @param string $operator Who runs it, e.g. "Cloudflare".
	 * @return string
	 */
	protected function privacy_text_naming( $service, $operator ) {
		return sprintf(
			/* translators: 1: anti-spam service name, e.g. "Cloudflare Turnstile"; 2: the company that runs it, e.g. "Cloudflare". */
			__( 'Our application form uses %1$s to tell real applicants from automated spam. When the form is shown, your browser loads the check from %2$s. When you apply, the result of the check and your IP address are sent to %2$s so it can confirm the application was not automated. We do not send anything you type into the form, or your CV, to %2$s. The privacy policy of %2$s explains how it handles this data.', 'vakanssi' ),
			$service,
			$operator
		);
	}

	/**
	 * The provider's name for the key test's messages.
	 *
	 * A subclass's label() and id() are third-party code: one that throws or
	 * answers something that is not text is logged, and the next one names the
	 * provider instead of the word "Array" or a crash. Private, so a subclass
	 * cannot override it (on PHP 7.4 a static or abstract method of the same
	 * name in a subclass still fails to load).
	 *
	 * @return string
	 */
	private function name_for_key_test() {
		foreach ( array( 'label', 'id' ) as $method ) {
			$name = SpamProviderResolver::safe_call( $this, $method, array(), 'string' );
			if ( $name['ok'] && '' !== $name['value'] ) {
				return (string) $name['value'];
			}
			if ( 'id' === $method && $name['ok'] ) {
				SpamProviderResolver::log_provider_fault( $this, 'id', 'answered nothing' );
			}
		}
		// An anonymous class's name carries a NUL byte and the file it was
		// declared in (and on PHP 7.4 is just "class@anonymous"): name the
		// nearest class it extends that has a real name.
		$class = new \ReflectionClass( $this );
		while ( $class->isAnonymous() && $class->getParentClass() ) {
			$class = $class->getParentClass();
		}
		return $class->getShortName();
	}

	/**
	 * Run one verification round trip on behalf of the settings screen's
	 * "Test these keys" button, and report the outcome in the operator's terms.
	 *
	 * Separate from {@see self::verify()} on purpose. verify() answers "should
	 * this applicant get through?", so it fails OPEN on an outage and speaks to
	 * a candidate. This answers "are these two keys correct and paired?", so an
	 * outage is a failure to report, and the wording names the key at fault.
	 *
	 * The distinction matters because the keys cannot be validated any other
	 * way: posting the secret with a dummy token returns `invalid-input-response`
	 * for a correct AND an incorrect secret alike (verified against live
	 * endpoints), so only a genuine token proves the pair.
	 *
	 * @param string $token A real challenge token obtained from the widget.
	 * @return array{ok:bool, message:string, detail:string}
	 */
	public function test_keys( $token ) {
		$token = (string) $token;

		if ( ! $this->is_configured() ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter both the site key and the secret key, then save, before testing.', 'vakanssi' ),
				'detail'  => '',
			);
		}

		if ( '' === $token ) {
			return array(
				'ok'      => false,
				'message' => __( 'The challenge did not produce a token, so the site key was rejected by the provider. Check the site key, and that this domain is allowed in your provider dashboard.', 'vakanssi' ),
				'detail'  => '',
			);
		}

		$result = Siteverify::post( $this->verify_url(), $this->secret(), $token, $this->remote_ip() );

		if ( is_wp_error( $result ) ) {
			return array(
				'ok'      => false,
				/* translators: %s: provider name. */
				'message' => sprintf( __( 'Could not reach %s to check the keys. This is a connection problem, not necessarily a wrong key.', 'vakanssi' ), $this->name_for_key_test() ),
				'detail'  => $result->get_error_message(),
			);
		}

		// Deliberately the raw `success` flag, NOT interpret(). interpret() is the
		// admit-this-applicant decision, which a provider may make stricter than
		// "accepted" (a score threshold, say), so a valid key pair could be
		// reported as "wrong keys". `success` alone is the provider-agnostic
		// answer to the only question this button asks: did the provider accept
		// this token with this secret.
		if ( ! empty( $result['success'] ) ) {
			$detail = '';
			return array(
				'ok'      => true,
				'message' => __( 'These keys work. The challenge is active on your application form.', 'vakanssi' ),
				'detail'  => $detail,
			);
		}

		$codes = isset( $result['error-codes'] ) && is_array( $result['error-codes'] ) ? $result['error-codes'] : array();

		return array(
			'ok'      => false,
			'message' => $this->explain_codes( $codes ),
			'detail'  => $codes ? implode( ', ', array_map( 'strval', $codes ) ) : '',
		);
	}

	/**
	 * Turn provider error codes into the cause an operator can act on.
	 *
	 * Challenge providers share this vocabulary (the `invalid-input-*` codes are
	 * documented alike), so it lives here rather than in each subclass.
	 *
	 * @param array<int, string> $codes Raw `error-codes` from siteverify.
	 * @return string
	 */
	protected function explain_codes( array $codes ) {
		$codes = array_map( 'strval', $codes );

		foreach ( array( 'invalid-input-secret', 'missing-input-secret', 'invalid-secret' ) as $secret_code ) {
			if ( in_array( $secret_code, $codes, true ) ) {
				/* translators: %s: provider name. */
				return sprintf( __( 'The secret key was rejected by %s. Copy it again from your provider dashboard.', 'vakanssi' ), $this->name_for_key_test() );
			}
		}

		// A token the provider will not accept, with a secret it DID accept,
		// almost always means the two keys come from different sites.
		foreach ( array( 'invalid-input-response', 'missing-input-response', 'timeout-or-duplicate' ) as $token_code ) {
			if ( in_array( $token_code, $codes, true ) ) {
				return __( 'The challenge token was rejected. This usually means the secret key does not belong to the same site as the site key.', 'vakanssi' );
			}
		}

		if ( array_intersect( array( 'invalid-keys', 'bad-request', 'sitekey-secret-mismatch' ), $codes ) ) {
			/* translators: %s: provider name. */
			return sprintf( __( '%s rejected the request. Check that both keys were copied in full.', 'vakanssi' ), $this->name_for_key_test() );
		}

		/* translators: %s: provider name. */
		return sprintf( __( '%s did not accept the challenge. Check both keys.', 'vakanssi' ), $this->name_for_key_test() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Default: site + secret text fields. Subclasses override to add fields.
	 */
	public function sanitize_settings( array $input ) {
		return array(
			'site'   => sanitize_text_field( isset( $input['site'] ) ? $input['site'] : '' ),
			'secret' => sanitize_text_field( isset( $input['secret'] ) ? $input['secret'] : '' ),
		);
	}

	/**
	 * The current request's client IP, validated. Mirrors
	 * {@see \Vakanssi\Modules\Intake\SpamGuard::rate_key()}'s validation, but
	 * returns '' (rather than a placeholder) on an invalid/missing address since
	 * an empty string tells {@see Siteverify::post()} to omit `remoteip` entirely.
	 *
	 * @return string
	 */
	protected function remote_ip() {
		return ClientIp::current();
	}
}
