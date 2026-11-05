<?php
/**
 * What a string filter returned, as a string that is safe to print.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one type check for every public filter whose string the plugin prints:
 * on a candidate page, an admin screen or in an email. Which filters those
 * are is not a list here: tests/Unit/PrintedFiltersAreTypeCheckedTest.php
 * classifies every `vakanssi/` filter and fails when a printed one is cast
 * bare. The printed elements of an array filter (`vakanssi/jobs/details_rows`,
 * `vakanssi/email/placeholders`) are checked here too, where they are printed.
 *
 * Each of those used to cast the value with `(string)`. A callback that
 * returned an array printed the word "Array" on the page (with a PHP warning),
 * and one that returned an object without __toString() stopped the page with a
 * fatal error. Here, those two fall back to the markup the filter was given
 * (for `vakanssi/jobs/apply_markup`, the caller passes the plugin's own
 * application form instead, see JobDetails::apply_html(); not the last string
 * in the chain, which apply_filters() does not report: a site callback's own
 * markup followed by a later array, or object without __toString(), prints
 * the plugin's form),
 * and a `_doing_it_wrong()` notice names the filter, so the developer sees
 * which callback is at fault while the candidate still sees a working page.
 *
 * Everything PHP casts to a string cleanly keeps its old result, so no site's
 * page changes: a string as it is, an object with __toString() as that string,
 * and `false`, `null`, a number or `true` as `(string)` makes them (so
 * `__return_false` still removes a block, as it always has).
 */
final class FilteredString {

	/**
	 * The filtered value as a string, or the default when it cannot be one.
	 *
	 * @param string $hook     The filter's name, for the notice.
	 * @param mixed  $value    What apply_filters() returned.
	 * @param string $fallback The value the filter was given.
	 * @return string
	 */
	public static function of( $hook, $value, $fallback ) {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( null === $value || is_scalar( $value ) || ( is_object( $value ) && method_exists( $value, '__toString' ) ) ) {
			return (string) $value;
		}

		_doing_it_wrong(
			esc_html( $hook ),
			esc_html( sprintf( 'The %1$s filter must return a string, but a callback returned %2$s. The default was used instead.', $hook, is_object( $value ) ? 'an object of class ' . get_class( $value ) : 'a value of type ' . gettype( $value ) ) ),
			'1.3.10'
		);

		return (string) $fallback;
	}

	/**
	 * The printed values of an array filter's return, each checked as of()
	 * checks one, where the filter returns, so every later reader of the
	 * array gets strings. A value that cannot be one falls back to the value
	 * under the same key before the callbacks ran, or '' for a key a callback
	 * added. A return that is not an array at all falls back to `$before`.
	 *
	 * @param string               $hook     The filter's name, for the notice.
	 * @param mixed                $filtered What apply_filters() returned (the printed keys).
	 * @param array<string, mixed> $before   The same keys as the filter was given them.
	 * @return array<string, string>
	 */
	public static function each( $hook, $filtered, array $before ) {
		if ( ! is_array( $filtered ) ) {
			_doing_it_wrong(
				esc_html( $hook ),
				esc_html( sprintf( 'The %s filter must return an array. The default was used instead.', $hook ) ),
				'1.3.10'
			);
			$filtered = $before;
		}

		$out = array();
		foreach ( $filtered as $key => $value ) {
			$fallback    = array_key_exists( $key, $before ) && ( is_string( $before[ $key ] ) || is_scalar( $before[ $key ] ) ) ? (string) $before[ $key ] : '';
			$out[ $key ] = self::of( $hook, $value, $fallback );
		}

		return $out;
	}
}
