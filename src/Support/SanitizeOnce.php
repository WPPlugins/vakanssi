<?php
/**
 * Lets a settings sanitizer recognise WordPress re-sanitizing its own output.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A registered option can be sanitized twice in one save.
 *
 * When the option does not exist yet (or still equals its registered default),
 * `update_option()` runs `sanitize_option()` and then hands the RESULT to
 * `add_option()`, which runs `sanitize_option()` again. A sanitizer that reads
 * form fields cannot treat its own output as a form: Admin's tab saves lost
 * their `_scope` marker and rebuilt every other tab as if its form were empty
 * (LinkedIn off, every job detail field hidden), and list sanitizers (the
 * Interviews one among them) cast their already-split lists to the string
 * "Array".
 *
 * The guard needs the value to reach the second pass unchanged; a third-party
 * `pre_update_option_*` filter, or a later `sanitize_option_*` filter, that
 * alters it defeats the match and the second pass runs as before.
 *
 * A sanitizer records what it returned; when the next value it is handed for
 * the same option is exactly that, the value has already been sanitized and is
 * returned untouched. The match is consumed, so only the one repeat is skipped.
 */
final class SanitizeOnce {

	/**
	 * Last value each option's sanitizer returned, keyed by option name.
	 *
	 * @var array<string, mixed>
	 */
	private static $last = array();

	/**
	 * Whether `$input` is the value this option's sanitizer just returned.
	 *
	 * @param string $option Option name.
	 * @param mixed  $input  Value about to be sanitized.
	 * @return bool
	 */
	public static function is_repeat( $option, $input ) {
		if ( ! array_key_exists( $option, self::$last ) || self::$last[ $option ] !== $input ) {
			return false;
		}

		unset( self::$last[ $option ] );

		return true;
	}

	/**
	 * Record and return a sanitizer's output.
	 *
	 * @param string $option Option name.
	 * @param mixed  $output Sanitized value.
	 * @return mixed The same value.
	 */
	public static function remember( $option, $output ) {
		self::$last[ $option ] = $output;

		return $output;
	}
}
