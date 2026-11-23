<?php
/**
 * Public-form spam protection.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake;

use Vakanssi\Support\ClientIp;
use Vakanssi\Support\RateCounter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Layered, dependency-free spam defence for the public application form:
 *
 *   - a honeypot field that real users never see and bots tend to fill;
 *   - a time-trap rejecting submissions that arrive implausibly fast;
 *   - per-IP rate limiting, plus a site-wide burst backstop.
 *
 * The counters go through {@see RateCounter}, which increments atomically in a
 * single SQL statement. They used to be `get_transient()` → `set_transient()`
 * read-modify-writes, which is only correct sequentially: measured against a
 * limit of 5/hour, 30 concurrent submissions from one IP all read the same value
 * and 28 were accepted. A flood is the one case these limits exist for, so the
 * counter has to be safe exactly when requests overlap.
 *
 * Each layer is filterable, and {@see check()} exposes a seam
 * (`vakanssi/intake/spam_check`) so a CAPTCHA or spam-scoring adapter can plug
 * in without this class taking a third-party dependency.
 */
class SpamGuard {

	/**
	 * Honeypot field name (looks plausible to bots).
	 */
	const HONEYPOT = 'vakanssi_website';

	/**
	 * Hidden timestamp field name.
	 */
	const TIMESTAMP = 'vakanssi_t';

	/**
	 * POST field carrying the synthetic-probe marker.
	 */
	const SYNTHETIC = 'vakanssi_synthetic';

	/**
	 * {@see RateCounter} key for the site-wide successful-submission counter.
	 */
	const BURST_KEY = 'intake_burst';

	/**
	 * {@see RateCounter} key counting applications rejected because the form
	 * they came from was older than {@see max_seconds()}.
	 *
	 * One of these is ordinary: somebody left a tab open over a long weekend.
	 * A steady stream of them is a symptom, and always the same one -- a page
	 * cache with a lifespan longer than the token window, serving every visitor
	 * a form that is already expired. Then EVERY anonymous application's first
	 * submit fails: the candidate is asked to send it again, keeps their typing
	 * ({@see SubmissionHandler::is_time_trap_by_a_person()}, within the retry
	 * storage cap) but must attach their CV again, and the site owner sees
	 * nothing at all because a rejected application is not an application.
	 * Counting them is what makes that visible.
	 *
	 * WP Rocket's default lifespan is 10 hours, so a default install has about
	 * five times the headroom it needs. "Cache Lifespan = 0" (never expire) is
	 * a common setting though, as are long-TTL CDN full-page caches, and a job
	 * page nobody edits is never otherwise purged.
	 */
	const STALE_KEY = 'intake_stale_form';

	/**
	 * Window the stale-form counter accumulates over, in seconds.
	 *
	 * A plain integer, not WEEK_IN_SECONDS: a class constant is evaluated when
	 * the class is loaded, and the unit suite runs with no WordPress, so
	 * referring to a core constant here fatals the whole Intake module before
	 * any test runs. It did, and ModuleRegistryTest caught it.
	 */
	const STALE_WINDOW = 604800;

	/**
	 * Minimum seconds between form render and submit.
	 *
	 * @return int
	 */
	public function min_seconds() {
		return (int) apply_filters( 'vakanssi/intake/min_seconds', 3 );
	}

	/**
	 * Upper bound on time-trap token age.
	 *
	 * The token is embedded in the (cacheable) job-page HTML, so this doubles
	 * as the freshness window for anonymous submissions that fall back from a
	 * stale nonce (see SubmissionHandler). Generous by default so ordinary page
	 * caching never blocks a real applicant, bounded so a captured token cannot
	 * be replayed indefinitely.
	 *
	 * @return int Seconds.
	 */
	public function max_seconds() {
		return (int) apply_filters( 'vakanssi/intake/max_seconds', 2 * DAY_IN_SECONDS );
	}

	/**
	 * Maximum submissions allowed per IP within the window.
	 *
	 * @return int
	 */
	public function rate_limit() {
		return (int) apply_filters( 'vakanssi/intake/rate_limit', 5 );
	}

	/**
	 * Rate-limit window in seconds.
	 *
	 * @return int
	 */
	public function rate_window() {
		return (int) apply_filters( 'vakanssi/intake/rate_window', HOUR_IN_SECONDS );
	}

	/**
	 * Print the hidden anti-spam fields for the form.
	 *
	 * Every dynamic slot below is escaped at the printf() call. The markup
	 * also survives wp_kses( ..., Svg::apply_form() ) unchanged, which the
	 * Elementor Apply widget relies on (see ApplyFormKsesTest).
	 *
	 * @return void
	 */
	public function print_fields() {
		// Hidden inside a 1px box that clips its overflow, rather than with
		// `left: -9999px`.
		//
		// A negative left offset is invisible in a left-to-right page because
		// overflow past the start edge is not scrollable, but RTL flips which
		// edge that is: on a Hebrew or Arabic site the same rule produced a
		// ~10,000px horizontal scrollbar on every page carrying the apply form.
		// A clipped 1px box occupies no space in either direction.
		//
		// Deliberately not `display: none` or `hidden`: the field has to look
		// fillable to a bot for the honeypot to catch anything. The style is
		// inline because the form must keep working when the site owner turns
		// Vakanssi's stylesheet off in Settings -> Appearance.
		//
		// The Elementor Apply widget prints this form through wp_kses(), and
		// before WordPress 6.9 safecss_filter_attr() drops `clip-path` and
		// `white-space` (and always drops the legacy `clip`). So the hiding must
		// not depend on them: the 1px box clips its overflow, and the label is
		// offset 1px down and 1px across inside it, so nothing of it falls on the
		// one visible pixel (measured in Chrome: vertical offset alone still
		// painted it). Every property involved is allowed by kses since 6.4, and
		// the offset is inside the clipped box, so an RTL page gains no
		// scrollbar.
		// `clip-path` stays as the belt for browsers and versions that keep it.
		printf(
			'<div style="position:absolute;width:1px;height:1px;margin:-1px;padding:0;border:0;overflow:hidden;clip-path:inset(50%%);white-space:nowrap" aria-hidden="true">'
				. '<label style="position:absolute;top:1px;left:1px">%1$s<input type="text" name="%2$s" tabindex="-1" autocomplete="off" value="" /></label></div>'
				. '<input type="hidden" name="%3$s" value="%4$s" />',
			esc_html__( 'Leave this field empty', 'vakanssi' ),
			esc_attr( self::HONEYPOT ),
			esc_attr( self::TIMESTAMP ),
			esc_attr( $this->issue_token() )
		);
	}

	/**
	 * The hidden anti-spam fields as a string.
	 *
	 * Callers that render the form (ApplicationForm) should call
	 * {@see print_fields()} directly instead: it emits the same bytes without
	 * round-tripping through an output buffer. This wrapper exists for callers
	 * (tests, mainly) that need the markup as a value rather than on the page.
	 *
	 * @return string
	 */
	public function fields() {
		ob_start();
		$this->print_fields();

		return (string) ob_get_clean();
	}

	/**
	 * Issue a signed time-trap token.
	 *
	 * The rendered timestamp is HMAC-signed with a site secret so a scripted
	 * submission cannot forge an old value to bypass the time-trap. Format is
	 * `<unix-ts>.<hmac-sha256>`.
	 *
	 * @param int|null $at Timestamp to sign (defaults to now). Testing seam.
	 * @return string
	 */
	public function issue_token( $at = null ) {
		$ts = null === $at ? time() : (int) $at;

		return $ts . '.' . $this->sign_ts( $ts );
	}

	/**
	 * Verify a time-trap token and return its timestamp, or 0 when invalid.
	 *
	 * @param string $token Submitted token.
	 * @return int Unix timestamp when the signature is valid, else 0.
	 */
	private function verify_token( $token ) {
		$token = (string) $token;
		$dot   = strrpos( $token, '.' );
		if ( false === $dot ) {
			return 0;
		}

		$ts  = substr( $token, 0, $dot );
		$sig = substr( $token, $dot + 1 );
		if ( '' === $ts || ! ctype_digit( $ts ) ) {
			return 0;
		}
		if ( ! hash_equals( $this->sign_ts( $ts ), $sig ) ) {
			return 0;
		}

		return (int) $ts;
	}

	/**
	 * HMAC-sign a timestamp with a site secret.
	 *
	 * @param string|int $ts Timestamp.
	 * @return string Hex signature.
	 */
	private function sign_ts( $ts ) {
		return hash_hmac( 'sha256', (string) $ts, wp_salt( 'auth' ) );
	}

	/**
	 * Issue a single-use marker for the compatibility probe.
	 *
	 * Only ever handed to a MANAGE_SETTINGS admin (see CompatibilityProbe);
	 * lets one loopback request through the throttles/nonce without touching
	 * counters or storing data.
	 *
	 * @return string ts.rand.hmac
	 */
	public function issue_synthetic_marker() {
		$ts   = time();
		$rand = wp_generate_password( 12, false );
		return $ts . '.' . $rand . '.' . $this->sign_synthetic( $ts, $rand );
	}

	/**
	 * Validate and burn a synthetic marker.
	 *
	 * @param string $marker The `<ts>.<rand>.<hmac>` marker from the request.
	 * @return bool
	 */
	public function consume_synthetic_marker( $marker ) {
		if ( ! is_string( $marker ) || '' === $marker ) {
			return false;
		}
		$parts = explode( '.', $marker );
		if ( 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return false;
		}
		if ( ! hash_equals( $this->sign_synthetic( (int) $parts[0], $parts[1] ), $parts[2] ) ) {
			return false;
		}
		if ( (int) $parts[0] < time() - 5 * MINUTE_IN_SECONDS ) {
			return false;
		}
		$used_key = 'vakanssi_synth_' . md5( $marker );
		if ( get_transient( $used_key ) ) {
			return false;
		}
		set_transient( $used_key, 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * @param int    $ts   Unix timestamp.
	 * @param string $rand Random component.
	 * @return string
	 */
	private function sign_synthetic( $ts, $rand ) {
		return hash_hmac( 'sha256', 'synthetic|' . $ts . '|' . $rand, wp_salt( 'auth' ) );
	}

	/**
	 * Run all spam checks against a submission.
	 *
	 * @param array<string, mixed> $request Sanitized values of the fields named by `vakanssi/intake/posted_fields`.
	 * @return true|\WP_Error True when clean, WP_Error otherwise.
	 */
	public function check( array $request ) {
		// Honeypot: must be empty. Deliberately NOT `! empty()`: PHP considers
		// the STRING "0" empty, so a bot filling every field with a zero walked
		// straight past this while every other filled value was caught. Only an
		// absent field, null, '' or an empty array counts as untouched — a
		// non-empty array is a hand-crafted payload, not a real browser filling
		// in a hidden text input.
		if ( isset( $request[ self::HONEYPOT ] ) ) {
			$pot     = $request[ self::HONEYPOT ];
			$touched = is_array( $pot ) ? array() !== $pot : '' !== (string) $pot;
			if ( $touched ) {
				return new \WP_Error( 'vakanssi_spam', __( 'Your submission was flagged as spam.', 'vakanssi' ) );
			}
		}

		// Time-trap: reject implausibly fast submissions. The timestamp is a
		// signed token; an invalid/forged/missing signature yields 0 and fails
		// closed, so a scripted post cannot forge an old value.
		$started = $this->verify_token( isset( $request[ self::TIMESTAMP ] ) ? $request[ self::TIMESTAMP ] : '' );
		$age     = $started > 0 ? time() - $started : -1;
		// The error data says whether the token itself was genuine. A signed
		// token sent too soon is a person (or a password manager) that filled
		// the form fast; a missing or forged one is not. SubmissionHandler
		// keeps the typing for the first only.
		if ( $started <= 0 || $age < $this->min_seconds() ) {
			return new \WP_Error( 'vakanssi_too_fast', __( 'Your submission was sent too quickly. Please try again.', 'vakanssi' ), array( 'signed' => $started > 0 ) );
		}
		if ( $age > $this->max_seconds() ) {
			// Counted, not just refused: see STALE_KEY. Site Health reads this
			// so a cache that is silently rejecting every application becomes
			// something the owner can see.
			RateCounter::increment( self::STALE_KEY, self::STALE_WINDOW );

			return new \WP_Error( 'vakanssi_too_slow', __( 'This page had been open too long, so your application was not sent. Please submit it again.', 'vakanssi' ) );
		}

		// Rate limit per IP.
		if ( $this->is_rate_limited() ) {
			return new \WP_Error( 'vakanssi_rate_limited', __( 'Too many submissions. Please try again later.', 'vakanssi' ) );
		}

		/**
		 * Filter the spam decision, allowing CAPTCHA or spam-scoring adapters to weigh in.
		 *
		 * Return a WP_Error to reject with its message, or false to reject with
		 * the generic spam message.
		 *
		 * @param true|false|\WP_Error $result  Current result (true = clean).
		 * @param array<string, mixed> $request The request array.
		 */
		$result = apply_filters( 'vakanssi/intake/spam_check', true, $request );
		if ( false === $result ) {
			return new \WP_Error( 'vakanssi_spam', __( 'Your submission was flagged as spam.', 'vakanssi' ) );
		}
		return $result;
	}

	/**
	 * Record one submission against the current IP's rate-limit counter.
	 *
	 * Returns the count AFTER this submission so the caller can enforce the
	 * limit on the value it just produced. An atomic counter alone still leaves
	 * the check-then-act gap: under a simultaneous burst every request can read
	 * "0 so far" before any of them has recorded, and the limit is exceeded by
	 * however many requests are in flight. Deciding on the increment's own
	 * result closes that — see {@see over_limit()}.
	 *
	 * @return int Submissions recorded for this IP in the current window.
	 */
	public function record() {
		return RateCounter::increment( $this->rate_key(), $this->rate_window() );
	}

	/**
	 * Whether a just-recorded submission count is past the limit.
	 *
	 * @param int $count Value returned by {@see record()}.
	 * @return bool
	 */
	public function over_limit( $count ) {
		return (int) $count > $this->rate_limit();
	}

	/**
	 * Whether the current IP has exceeded the rate limit.
	 *
	 * @return bool
	 */
	private function is_rate_limited() {
		return RateCounter::get( $this->rate_key() ) >= $this->rate_limit();
	}

	/**
	 * Counter key for the current client IP.
	 *
	 * @return string
	 */
	private function rate_key() {
		$ip = ClientIp::current();
		$ip = '' !== $ip ? $ip : 'unknown';

		return 'intake_' . md5( $ip );
	}

	/**
	 * Max endpoint hits (valid or not) allowed per IP within the window.
	 *
	 * Deliberately more generous than the successful-submission limit so a
	 * fumbling applicant is not blocked, while an invalid-request flood from one
	 * IP is throttled.
	 *
	 * @return int
	 */
	public function attempt_limit() {
		return (int) apply_filters( 'vakanssi/intake/attempt_limit', 20 );
	}

	/**
	 * Count one endpoint hit (valid or not) against the current IP.
	 *
	 * @return void
	 */
	public function note_attempt() {
		RateCounter::increment( $this->attempt_key(), $this->rate_window() );
	}

	/**
	 * Whether the current IP has exceeded the per-IP attempt cap.
	 *
	 * @return bool
	 */
	public function is_attempt_flooded() {
		$limit = $this->attempt_limit();

		return $limit > 0 && RateCounter::get( $this->attempt_key() ) >= $limit;
	}

	/**
	 * Max successful submissions allowed site-wide within the window.
	 *
	 * A backstop against distributed floods that rotate IPs (which the per-IP
	 * caps never see). 0 or negative disables it.
	 *
	 * @return int
	 */
	public function burst_limit() {
		return (int) apply_filters( 'vakanssi/intake/burst_limit', 100 );
	}

	/**
	 * Count one successful submission against the site-wide burst counter.
	 *
	 * @return void
	 */
	public function note_submission() {
		RateCounter::increment( self::BURST_KEY, $this->rate_window() );
	}

	/**
	 * Whether the site-wide successful-submission burst cap is exceeded.
	 *
	 * @return bool
	 */
	public function is_burst_exceeded() {
		$limit = $this->burst_limit();

		return $limit > 0 && RateCounter::get( self::BURST_KEY ) >= $limit;
	}

	/**
	 * Counter key for the current IP's raw-attempt counter.
	 *
	 * @return string
	 */
	private function attempt_key() {
		$ip = ClientIp::current();
		$ip = '' !== $ip ? $ip : 'unknown';

		return 'intake_att_' . md5( $ip );
	}
}
