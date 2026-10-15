<?php
/**
 * Resolves and wires the active anti-spam challenge provider.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake\Spam;

use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the active {@see SpamProvider} from {@see AntispamSettings} and wires
 * it into the three seams the public intake form exposes: rendering the widget
 * markup, enqueueing the vendor script, and verifying the challenge as an
 * additive step in the `vakanssi/intake/spam_check` pipeline. Resolution is
 * lazy and memoized so the `vakanssi/intake/spam_providers` filter is fully
 * populated by the time any callback fires — a module that registers its own
 * providers does so during its own boot, which may run after this class's
 * constructor.
 */
final class SpamProviderResolver {

	/**
	 * Memoized active provider.
	 *
	 * @var SpamProvider|null
	 */
	private $active = null;

	/**
	 * Whether {@see self::active()} has already resolved.
	 *
	 * @var bool
	 */
	private $resolved = false;

	/**
	 * Hook the three seams.
	 *
	 * @return void
	 */
	public function register() {
		// Priority 20: the challenge renders after everything else hooked into
		// the form-fields seam at the default priority 10, so it sits
		// right above the consent checkbox and the submit button. That is where
		// a challenge conventionally lives, and for a widget that only appears
		// when a visitor must click through, it is the spot where popping in
		// disturbs the least: next to the action, not between the fields.
		add_action( 'vakanssi/intake/form_fields', array( $this, 'render_field' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'vakanssi/intake/spam_check', array( $this, 'verify_filter' ), 10, 2 );
		add_filter( 'vakanssi/intake/posted_fields', array( $this, 'posted_fields' ) );
	}

	/**
	 * Name the active provider's token field, so the apply handler reads it.
	 *
	 * @param string[] $names Field names.
	 * @return string[]
	 */
	public function posted_fields( $names ) {
		$names = (array) $names;
		$field = $this->token_field();
		if ( '' !== $field ) {
			$names[] = $field;
		}
		return $names;
	}

	/**
	 * The request field the active, configured provider posts its token in,
	 * as its `request_field()` names it, or '' when there is none.
	 *
	 * The apply handler leaves this field out of the values it keeps for a
	 * retry: the token is a credential, not something the applicant typed, and
	 * the widget rendered on the retry page posts its own. A field
	 * a provider names on the `vakanssi/intake/posted_fields` filter itself,
	 * rather than through `request_field()`, is not known here.
	 *
	 * @return string
	 */
	public function token_field() {
		$p     = $this->active_configured();
		$field = $p ? self::call_optional( $p, 'request_field' ) : null;

		return is_string( $field ) ? $field : '';
	}

	/**
	 * Echo the active provider's widget markup inside the form.
	 *
	 * @param int $post_id Job post id the form is rendered for.
	 * @return void
	 */
	public function render_field( $post_id ) {
		$p = $this->active_configured();
		if ( ! $p ) {
			return;
		}
		// A CAPTCHA widget is a placeholder <div> with `data-*` attributes the
		// vendor script reads; the apply-form allowlist keeps those. The cast is
		// inside the guarded call because a returned object's __toString() can
		// throw, and a provider that breaks must not take the job page with it:
		// the form still submits, the challenge simply is not there. An answer
		// that is not text (an array would print as "Array") is dropped the same way.
		$markup = self::call_contained(
			$p,
			'render_field',
			static function ( $provider ) use ( $post_id ) {
				$answer = $provider->render_field( (int) $post_id );
				if ( ! self::is_text( $answer ) ) {
					self::log_provider_fault( $provider, 'render_field', 'answered a ' . gettype( $answer ) . ' instead of markup' );
					return null;
				}
				return (string) $answer;
			}
		);
		if ( ! $markup['ok'] || null === $markup['value'] ) {
			return;
		}
		echo wp_kses( Svg::strip_unsafe_elements( (string) $markup['value'] ), Svg::apply_form() );
	}

	/**
	 * Enqueue the vendor script, only on single job pages.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! is_singular( JobPostType::POST_TYPE ) ) {
			return;
		}
		$p = $this->active_configured();
		if ( ! $p ) {
			return;
		}
		self::call_contained(
			$p,
			'enqueue',
			static function ( $provider ) {
				$provider->enqueue();
				return true;
			}
		);
	}

	/**
	 * Additive spam_check filter: honor a prior rejection, else defer to the provider.
	 *
	 * An earlier WP_Error or `false` is returned unchanged; only `true` is
	 * handed to the active provider.
	 *
	 * A provider that throws is treated as a provider that could not answer: the
	 * fault is logged (class and throw site only) and the `fail_open` setting
	 * decides what the applicant gets, exactly as for a transport error. Letting
	 * it escape would end the application in an uncaught fatal, which PHP logs
	 * WITH the exception message, and a message can carry the provider's secret
	 * and the applicant's token (a third-party `pre_http_request` callback can
	 * throw with the whole request body).
	 *
	 * @param true|false|\WP_Error $result  Current decision.
	 * @param array<string, mixed> $request Request array.
	 * @return true|false|\WP_Error
	 */
	public function verify_filter( $result, $request ) {
		if ( is_wp_error( $result ) || false === $result ) {
			return $result;
		}
		$p = $this->active_configured( $failed );
		if ( $failed ) {
			return self::unavailable_answer();
		}
		if ( null === $p ) {
			return $result;
		}
		$verdict = self::call_contained(
			$p,
			'verify',
			static function ( $provider ) use ( $request ) {
				return $provider->verify( is_array( $request ) ? $request : array() );
			}
		);
		if ( $verdict['ok'] ) {
			$answer = $verdict['value'];
			if ( true === $answer || false === $answer || is_wp_error( $answer ) ) {
				return $answer;
			}
			// A provider that answers anything else (a forgotten return, for
			// instance) would otherwise pass every applicant. The type is named,
			// never the value: it came from the provider.
			self::log_provider_fault( $p, 'verify', 'answered ' . gettype( $answer ) . ' instead of true, false or WP_Error' );
		}

		return self::unavailable_answer();
	}

	/**
	 * What an applicant gets when the active provider could not answer.
	 *
	 * The same choice as a transport failure: the `fail_open` setting decides,
	 * and the baseline honeypot, time-trap and rate limit have already run. A
	 * filter that throws is not allowed to decide it by crashing.
	 *
	 * @return true|\WP_Error
	 */
	private static function unavailable_answer() {
		$unavailable = new \WP_Error(
			'vakanssi_captcha_unavailable',
			__( 'We could not check the anti-spam challenge just now. Please try again in a moment.', 'vakanssi' )
		);
		try {
			$default = (bool) ( AntispamSettings::current()['fail_open'] ?? true );
			/** This filter is documented in AbstractChallengeProvider::verify(). */
			$open = (bool) apply_filters( 'vakanssi/antispam/fail_open', $default, $unavailable );
		} catch ( \Throwable $e ) {
			self::log_provider_fault( 'vakanssi/antispam/fail_open', 'callback', $e );
			return $unavailable;
		}

		return $open ? true : $unavailable;
	}

	/**
	 * The active provider only if it is real and configured, else null (→ baseline only).
	 *
	 * @return SpamProvider|null
	 */
	private function active_configured( &$failed = null ) {
		$failed = false;
		$p      = $this->active();
		if ( null === $p ) {
			return null;
		}
		$id         = self::safe_call( $p, 'id', array(), 'string' );
		$configured = self::safe_call( $p, 'is_configured', array(), 'bool' );
		if ( $id['ok'] && '' === $id['value'] ) {
			self::log_provider_fault( $p, 'id', 'answered nothing' );
		}
		if ( ! $id['ok'] || ! $configured['ok'] || '' === $id['value'] ) {
			// The provider could not even say what it is. That is not the same
			// as "no provider configured": the operator switched one on, so the
			// applicant's answer is the fail_open one, not a free pass.
			$failed = true;
			return null;
		}
		if ( 'none' === $id['value'] || true !== $configured['value'] ) {
			return null;
		}
		return $p;
	}

	/**
	 * Memoized active provider from settings.
	 *
	 * @return SpamProvider|null
	 */
	public function active() {
		if ( $this->resolved ) {
			return $this->active;
		}
		$this->resolved = true;
		$providers      = $this->providers();
		$settings       = AntispamSettings::current();
		$id             = isset( $settings['provider'] ) ? (string) $settings['provider'] : 'none';
		$this->active   = isset( $providers[ $id ] ) ? $providers[ $id ]
			: ( isset( $providers['none'] ) ? $providers['none'] : null );
		return $this->active;
	}

	/**
	 * Whether an optional provider method is callable from outside the provider.
	 *
	 * The optional methods (`request_field()`, `widget_script()`, `site_key()`,
	 * `test_keys()`) are not on {@see SpamProvider}. A protected or private one
	 * passes method_exists() and then fatals when called, so is_callable() is
	 * used: a `__call()` forwarder counts, so a decorator around a real
	 * provider keeps working. Callable does not mean the call succeeds; use
	 * {@see self::call_optional()} to make it.
	 *
	 * @param mixed  $provider Provider.
	 * @param string $method   Method name.
	 * @return bool
	 */
	public static function can_call( $provider, $method ) {
		return is_object( $provider ) && is_callable( array( $provider, $method ) );
	}

	/**
	 * Call an optional provider method, or return null when it is unavailable.
	 *
	 * The method is absent (`$absent` true, nothing logged) when it is not callable
	 * from outside, or when it is not a public declared method (so the call went
	 * through `__call()`) and that call throws or answers null. That covers a
	 * decorator around a provider that lacks the method, however its `__call()`
	 * refuses: a BadMethodCallException, PHP's own "undefined method" Error, a
	 * TypeError from a `call_user_func_array()` forwarder on PHP 8, or the warning
	 * and null the same forwarder gives on PHP 7.4. The cost: a real fault inside a
	 * method reached through `__call()` is not logged.
	 *
	 * A public declared method that throws is a fault. A provider's broken extra must
	 * not answer an applicant or an admin screen with a fatal, so the error is caught,
	 * logged ({@see self::log_provider_fault()}) and handed back in `$error`.
	 *
	 * Anything the method prints is discarded: these methods return values, and stray
	 * output would corrupt the key tester's JSON reply. Buffers the method leaves open
	 * are closed back to the caller's level, including past an output handler that
	 * throws while being closed (logged separately). Output still reaches the response
	 * in one case: a buffer PHP refuses to remove ends the cleanup, and whatever the
	 * method printed into it is flushed at shutdown. The caller still validates the
	 * returned value's type. Required interface methods are called directly.
	 *
	 * @param mixed           $provider Provider.
	 * @param string          $method   Method name.
	 * @param array<mixed>    $args     Arguments.
	 * @param \Throwable|null $error    Set to the caught fault, or null.
	 * @param bool|null       $absent   Set to whether the method is absent.
	 * @return mixed|null
	 */
	public static function call_optional( $provider, $method, array $args = array(), &$error = null, &$absent = null ) {
		$error  = null;
		$absent = ! self::can_call( $provider, $method );
		if ( $absent ) {
			return null;
		}
		$declared = self::declares_public_method( $provider, $method );
		$level    = ob_get_level();
		ob_start();
		try {
			$value = call_user_func_array( array( $provider, $method ), $args );
			if ( ! $declared && null === $value ) {
				// A forwarder answering null for a method the wrapped provider does
				// not have: PHP 7.4 lands here where PHP 8 throws.
				$absent = true;
				return null;
			}
			return $value;
		} catch ( \Throwable $e ) {
			if ( ! $declared ) {
				$absent = true;
				return null;
			}
			$error = $e;
			self::log_provider_fault( $provider, $method, $e );
			return null;
		} finally {
			self::discard_buffers_above( $level, $provider, $method );
		}
	}

	/**
	 * Run one call into provider code with nothing allowed to escape.
	 *
	 * The interface methods are not optional, so there is no absent/fault split
	 * here: anything that throws is a fault, logged as class and throw site only.
	 * The exception MESSAGE is never logged or shown, because a provider's
	 * exception can carry its own secret key and the applicant's token. Output the
	 * call prints is discarded, and buffers it leaves open are closed, so a
	 * provider cannot print past the apply-form allowlist or swallow the page.
	 *
	 * @param mixed    $provider Provider (or a label, for a hook callback).
	 * @param string   $method   Method name, for the log line.
	 * @param callable $call     Receives the provider, returns its answer.
	 * @return array{ok: bool, value: mixed} `ok` false when the call broke.
	 */
	public static function call_contained( $provider, $method, callable $call ) {
		$level = ob_get_level();
		ob_start();
		try {
			return array(
				'ok'    => true,
				'value' => $call( $provider ),
			);
		} catch ( \Throwable $e ) {
			self::log_provider_fault( $provider, $method, $e );
			return array(
				'ok'    => false,
				'value' => null,
			);
		} finally {
			self::discard_buffers_above( $level, $provider, $method );
		}
	}

	/**
	 * Call an interface method on a provider and say plainly how it went.
	 *
	 * For the admin screens, which ask every registered provider (including ones
	 * a third party added) for its label, fields and state while rendering or
	 * saving. One broken provider must not take the screen with it.
	 *
	 * The answer is cast to `$type` INSIDE the guarded call, because a returned
	 * object's `__toString()` can throw: casting it at the call site would put the
	 * exception, and whatever its message carries, back on the screen.
	 *
	 * There is no fallback parameter and no sentinel. The outcome says whether the
	 * call worked, and each caller decides in one line what an empty answer means
	 * where it stands: an empty `id()` is a broken provider, an empty
	 * `sanitize_settings()` is a provider clearing its keys.
	 *
	 * `string_map` is for an answer whose own values are stored and printed later.
	 * Each value is cast inside the guard, and the outcome says whether every one
	 * of them could be: a half-usable answer is not stored, because that would
	 * drop a key in silence.
	 *
	 * @param mixed        $provider Provider.
	 * @param string       $method   Method name.
	 * @param array<mixed> $args     Arguments.
	 * @param string       $type     'string', 'bool', 'array' or 'string_map'.
	 * @return array{ok: bool, value: mixed} For `string_map`, `value` is
	 *                                       `array{map: array<string, string>, complete: bool}`.
	 */
	public static function safe_call( $provider, $method, array $args = array(), $type = 'string' ) {
		$outcome = self::call_contained(
			$provider,
			$method,
			static function ( $p ) use ( $method, $args, $type ) {
				$provider = $p;
				$answer   = call_user_func_array( array( $p, $method ), $args );
				if ( 'bool' === $type ) {
					return (bool) $answer;
				}
				if ( 'array' === $type ) {
					return is_array( $answer ) ? $answer : array();
				}
				if ( 'string_map' === $type ) {
					if ( ! is_array( $answer ) ) {
						// Not a settings slice at all. Say so in the log the
						// operator's notice points at: the TYPE only, never the
						// value, which came from the provider.
						self::log_provider_fault( $provider, $method, 'answered a ' . gettype( $answer ) . ' instead of an array of settings' );
						return array(
							'map'      => array(),
							'complete' => false,
						);
					}
					$map      = array();
					$complete = true;
					foreach ( $answer as $key => $item ) {
						// Null stores as an empty string, like any other scalar.
						// A cast only ever uses a DECLARED __toString(): one a
						// __call() would forward is not used, and casting such a
						// value throws, which fails the whole call.
						if ( self::is_text( $item ) ) {
							$map[ (string) $key ] = (string) $item;
						} else {
							// Same again for one value inside an otherwise fine
							// answer: the notice sends the operator to the log.
							self::log_provider_fault( $provider, $method, 'answered a ' . gettype( $item ) . ' this plugin cannot store as text' );
							$complete = false;
						}
					}
					return array(
						'map'      => $map,
						'complete' => $complete,
					);
				}
				if ( ! self::is_text( $answer ) ) {
					// An array would become the text "Array" (a label, an id)
					// with a PHP warning. Not text is a fault, logged by type.
					self::log_provider_fault( $provider, $method, 'answered a ' . gettype( $answer ) . ' instead of text' );
					return null;
				}
				return (string) $answer;
			}
		);
		// A 'string' answer is always a string, so null means it was not text.
		if ( 'string' === $type && $outcome['ok'] && null === $outcome['value'] ) {
			$outcome['ok'] = false;
		}
		return $outcome;
	}

	/**
	 * Whether a value a provider returned can be used as text.
	 *
	 * Null and scalars can. An object only through a DECLARED __toString(): one a
	 * __call() would forward is not used, and casting such a value throws.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_text( $value ) {
		return null === $value || is_scalar( $value ) || ( is_object( $value ) && method_exists( $value, '__toString' ) );
	}

	/**
	 * Whether the provider declares `$method` as a public method of its own.
	 *
	 * `method_exists()` is also true for a private or protected method, and a call
	 * to one from outside is routed to `__call()` when the provider has one, so
	 * only a public declared method is the provider's own answer.
	 *
	 * @param mixed  $provider Provider.
	 * @param string $method   Method name.
	 * @return bool
	 */
	private static function declares_public_method( $provider, $method ) {
		if ( ! is_object( $provider ) || ! method_exists( $provider, $method ) ) {
			return false;
		}
		try {
			return ( new \ReflectionMethod( $provider, $method ) )->isPublic();
		} catch ( \ReflectionException $e ) {
			return false;
		}
	}

	/**
	 * Close every output buffer the provider left open above `$level`.
	 *
	 * Stops at a buffer PHP will not remove. A handler that throws while being
	 * closed is logged and the cleanup carries on, because PHP removes that buffer
	 * anyway; the second stop (its buffer still there) is defensive and has not been
	 * reachable on any tested version.
	 *
	 * @param int    $level    Output-buffer level to return to.
	 * @param mixed  $provider Provider, for the log line.
	 * @param string $method   Method, for the log line.
	 * @return void
	 */
	private static function discard_buffers_above( $level, $provider, $method ) {
		while ( ob_get_level() > $level ) {
			$before = ob_get_level();
			$status = ob_get_status();
			if ( empty( $status['flags'] ) || ! ( (int) $status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				return;
			}
			try {
				if ( ! ob_end_clean() ) {
					return;
				}
			} catch ( \Throwable $handler_error ) {
				self::log_provider_fault( $provider, $method . '() output handler', $handler_error );
				if ( ob_get_level() >= $before ) {
					return;
				}
			}
		}
	}

	/**
	 * Faults already logged in this request, keyed by provider class (or type)
	 * and method.
	 *
	 * @var array<string, true>
	 */
	private static $logged_faults = array();

	/**
	 * Write an anti-spam provider fault to the PHP error log, once per provider
	 * CLASS and method. The apply handler reads the field names twice on a failed
	 * application, and the settings screen rebuilds its provider objects for every
	 * card it renders, so keying this on the object would repeat the line.
	 *
	 * The guard lives for the PHP process, which for a web request is the request.
	 * In a long-running process (WP-CLI, a queue worker) a fault that repeats is
	 * logged once for the whole run; {@see self::forget_logged_faults()} clears it.
	 * Two live instances of one class with different settings also share the line.
	 *
	 * The exception MESSAGE is never logged. A provider's exception can carry the
	 * values it was working with, and on this path those include its own secret key
	 * and the applicant's challenge token: a third-party `pre_http_request` callback
	 * can throw with the whole request body. The exception class and the throw site
	 * say what failed and where without copying any of it.
	 *
	 * @param mixed             $provider Provider.
	 * @param string            $method   Method that failed.
	 * @param \Throwable|string $error    The caught error, or a fixed description
	 *                                    of what was wrong with its answer (never
	 *                                    a value the provider supplied).
	 * @return void
	 */
	public static function log_provider_fault( $provider, $method, $error ) {
		// A string is logged as itself: the label a hook-callback fault was
		// reported under, or a string a filter registered as a provider. Any
		// other non-object is logged by its type.
		if ( is_object( $provider ) ) {
			$class = get_class( $provider );
		} else {
			$class = is_string( $provider ) ? $provider : gettype( $provider );
		}
		$key = $class . '::' . $method;
		if ( isset( self::$logged_faults[ $key ] ) ) {
			return;
		}
		self::$logged_faults[ $key ] = true;

		$where = $error instanceof \Throwable ? $error->getFile() . ':' . $error->getLine() : 'the provider';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- fault isolation for a third-party anti-spam provider; the operator needs the cause and there is no dedicated logger.
		error_log(
			sprintf(
				'vakanssi: anti-spam provider %s::%s() failed: %s at %s',
				self::log_safe( $class, 200 ),
				self::log_safe( $method, 100 ),
				self::log_safe( $error instanceof \Throwable ? get_class( $error ) : (string) $error, 150 ),
				self::log_safe( $where, 200 )
			)
		);
	}

	/**
	 * Forget which faults have been logged.
	 *
	 * The guard is process-static, so a long-running process (or a test suite,
	 * where one file's fault would otherwise silence another's) needs a way to
	 * start again.
	 *
	 * @return void
	 */
	public static function forget_logged_faults() {
		self::$logged_faults = array();
	}

	/**
	 * One printable log fragment: a single line, valid UTF-8, capped in bytes.
	 *
	 * An anonymous class name carries a NUL byte and a file path, and a class or path
	 * can be non-ASCII, so in valid UTF-8 only control characters and the Unicode
	 * line separators are replaced. Text that is not valid UTF-8 has every non-ASCII
	 * byte replaced with `?`, because there is no safe way to keep part of it. The
	 * cap never splits a UTF-8 character, with or without mbstring (WordPress does
	 * not require it).
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum bytes.
	 * @return string
	 */
	private static function log_safe( $text, $max ) {
		$text = (string) $text;
		if ( 1 !== preg_match( '//u', $text ) ) {
			$text = (string) preg_replace( '/[\x80-\xFF]/', '?', $text );
		}
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text );
		$text = (string) preg_replace( '/[\x{0085}\x{2028}\x{2029}]+/u', ' ', $text );
		if ( strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = substr( $text, 0, $max );
		if ( 1 !== preg_match( '//u', $cut ) ) {
			// The byte cut landed inside a character; drop that partial sequence.
			$cut = (string) preg_replace( '/(?:[\xC0-\xFF][\x80-\xBF]*)$/', '', $cut );
		}
		return $cut . '...';
	}

	/**
	 * The registered anti-spam providers, id => provider.
	 *
	 * @return array<string, SpamProvider>
	 */
	private function providers() {
		return self::registered();
	}

	/**
	 * Widget-script descriptors of the registered providers, keyed by provider id.
	 *
	 * The settings screen's key-tester needs to load a provider's own widget to
	 * obtain a real token. Those URLs used to be a hardcoded map inside
	 * settings-antispam.js, which meant the shipped JavaScript named every
	 * provider it knew of, whether or not the site used it. Built from the
	 * providers actually registered, and the script itself names no vendor: each descriptor tells it what to load,
	 * which global the vendor API lands on and which call shape drives it (see
	 * {@see AbstractChallengeProvider::widget_script()}).
	 *
	 * A malformed descriptor is dropped rather than forwarded: `global` is
	 * interpolated as a property name in the browser and `src` becomes a
	 * script element, so both are validated here.
	 *
	 * @return array<string, array{src: string, global: string, mode: string}>
	 */
	public static function widget_scripts() {
		$out = array();

		foreach ( self::registered() as $id => $provider ) {
			$spec = self::call_optional( $provider, 'widget_script' );
			if ( ! is_array( $spec ) || empty( $spec['src'] ) || empty( $spec['global'] ) ) {
				continue;
			}

			// Strings only: a descriptor value whose __toString() throws would
			// otherwise take the settings and Tools screens down when cast.
			if ( ! is_string( $spec['src'] ) || ! is_string( $spec['global'] ) ) {
				continue;
			}
			$src    = esc_url_raw( $spec['src'], array( 'https' ) );
			$global = $spec['global'];

			// `mode` has a safe default and an allowlist below, so a wrong one
			// costs the provider its default shape, not its tester.
			$mode = isset( $spec['mode'] ) && is_string( $spec['mode'] ) ? $spec['mode'] : 'render';

			if ( '' === $src || ! preg_match( '/^[A-Za-z_$][\w$]*$/', $global ) ) {
				continue;
			}

			$out[ (string) $id ] = array(
				'src'    => $src,
				'global' => $global,
				'mode'   => 'execute' === $mode ? 'execute' : 'render',
			);
		}

		return $out;
	}

	/**
	 * Every registered anti-spam provider, keyed by id. Public so the settings
	 * screen (which needs the same list to render the provider chooser + per-
	 * provider key cards) shares this one source of truth instead of duplicating
	 * the defaults + filter call.
	 *
	 * @return array<string, SpamProvider>
	 */
	public static function registered() {
		$defaults = array(
			'none'      => new NullProvider(),
			'turnstile' => new TurnstileProvider( AntispamSettings::for_provider( 'turnstile' ) ),
		);

		/**
		 * Filter the registered anti-spam providers.
		 *
		 * @param array<string, SpamProvider> $defaults id => provider.
		 */
		$providers = apply_filters( 'vakanssi/intake/spam_providers', $defaults );
		return is_array( $providers ) ? $providers : $defaults;
	}
}
