<?php
/**
 * Site-local wall-clock time resolver.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves a wall-clock string ("2026-12-15T10:00", what an `<input
 * type="datetime-local">` submits) to a Unix timestamp, in the site's timezone,
 * correctly for the date being resolved rather than for today.
 *
 * ## Why this exists
 *
 * The interview drawer islands used to do this arithmetic in JavaScript:
 *
 *     Date.UTC( y, m, d, h, i ) / 1000 - tzOffset * 60
 *
 * where `tzOffset` came from `get_option( 'gmt_offset' )`. That option is the
 * site's offset at the moment the page was rendered, not its offset on the
 * interview's own date, so on any site using a named timezone every interview
 * booked across a daylight-saving changeover was stored an hour away from what
 * the recruiter typed. Storage (`gmdate()` on an absolute timestamp) and display
 * (`wp_date()`) were both already correct, which is what made it invisible: the
 * one wrong link produced a self-consistent wrong answer that the `.ics`, the
 * invite email and every page that shows the time all faithfully repeated.
 *
 * The fix is to stop converting where the offset is unknowable and let PHP's
 * timezone database do it, which is what {@see \Vakanssi\Modules\Jobs\JobFields}
 * already does for a job's closing date.
 *
 * ## WordPress-free by construction
 *
 * The timezone is a parameter (defaulting to {@see wp_timezone()} only when
 * omitted) so the resolver is unit-testable against real DST zones without a WP
 * bootstrap.
 */
final class LocalTime {

	/**
	 * `YYYY-MM-DD`, then `T` or a space, then `HH:MM` with optional `:SS`.
	 * Anchored at both ends: a REST body is untrusted, and a trailing-garbage
	 * match would let `DateTime` interpret something the operator never typed.
	 */
	const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/';

	/**
	 * Resolve one site-local wall-clock string to a Unix timestamp.
	 *
	 * Returns 0 — never an exception, never a rolled-over date — for anything
	 * that is not a real calendar moment, so callers keep their existing "no
	 * time given" branch. `DateTime` alone would turn `2026-13-01` into January
	 * 2027 and `2026-02-30` into March, so the components are range-checked
	 * with {@see checkdate()} before it is handed the string.
	 *
	 * Two daylight-saving edge cases, both left to PHP's timezone database
	 * because both of its answers are the useful ones:
	 *
	 * - A time skipped by the clocks springing forward (02:30 on a day the zone
	 *   jumps 02:00 to 03:00) shifts forward by the gap, landing on a real
	 *   moment rather than refusing the time.
	 * - A time that happens twice when the clocks fall back resolves to the
	 *   first (still-daylight-saving) occurrence.
	 *
	 * @param mixed              $local Wall-clock string; anything else is rejected.
	 * @param \DateTimeZone|null $tz    Zone to read it in. Defaults to the site's.
	 * @return int Unix timestamp, or 0 when the input is not a real moment.
	 */
	public static function to_timestamp( $local, ?\DateTimeZone $tz = null ) {
		if ( ! is_string( $local ) ) {
			return 0;
		}

		$local = trim( $local );
		if ( '' === $local ) {
			return 0;
		}

		// No /u modifier on purpose: the pattern is ASCII-only, and `preg_match`
		// with /u returns null (not false) on invalid UTF-8, which would read as
		// a match failure here only by luck. Without it, malformed bytes simply
		// fail to match, which is the answer we want.
		if ( ! preg_match( self::PATTERN, $local, $m ) ) {
			return 0;
		}

		$year   = (int) $m[1];
		$month  = (int) $m[2];
		$day    = (int) $m[3];
		$hour   = (int) $m[4];
		$minute = (int) $m[5];
		$second = isset( $m[6] ) ? (int) $m[6] : 0;

		if ( ! checkdate( $month, $day, $year ) ) {
			return 0;
		}
		if ( $hour > 23 || $minute > 59 || $second > 59 ) {
			return 0;
		}

		$tz = $tz ? $tz : self::site_timezone();

		try {
			$dt = new \DateTimeImmutable(
				sprintf( '%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second ),
				$tz
			);
		} catch ( \Exception $e ) {
			return 0;
		}

		return $dt->getTimestamp();
	}

	/**
	 * The site's timezone, or UTC outside WordPress (unit tests always pass an
	 * explicit zone, so this fallback only guards a misuse).
	 *
	 * @return \DateTimeZone
	 */
	private static function site_timezone() {
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}

		return new \DateTimeZone( 'UTC' );
	}
}
