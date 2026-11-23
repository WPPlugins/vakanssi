<?php
/**
 * Keep a broken translation from crashing a screen.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Falls back to the English string when a translation of a format string
 * would make sprintf() fail.
 *
 * Community translations reach sites through wordpress.org language packs,
 * and a translator can approve a string whose placeholders do not match the
 * original (translate.wordpress.org warns but allows it). On PHP 8 a
 * translation that asks for more arguments than the code passes, such as
 * `%3$s` where the original has two, throws ArgumentCountError, and a broken
 * specifier (`%ש`, a lone `%` at the end) throws ValueError: either one stops
 * the whole screen. On PHP 7.4 sprintf() returns false instead, so the text
 * disappears. Another WordPress hiring plugin had a settings page crash for
 * its Russian users this way.
 *
 * Only those two cases are caught; a translation that drops a placeholder or
 * changes `%d` to `%s` cannot crash sprintf(), so it is left alone. A
 * translation with a `*` width is always refused (no string of this plugin
 * has one), and a pair whose original this parser cannot read is left alone. The check
 * runs only when the translation differs from the original and contains a
 * `%`, so English sites and most strings pay one comparison.
 */
final class TranslationGuard {

	/**
	 * One PHP format specifier from its `%`: argnum, flags, width, precision,
	 * the ignored `l` length modifier, then the conversion. Byte-based like
	 * PHP's own parser (a `'` flag takes the next byte as the padding).
	 */
	const SPECIFIER = '/\G%(?:([0-9]+)\$)?(?:[-+ 0]|\'.)*(\*|[0-9]+)?(?:\.(\*|[0-9]*))?l?([bcdeEfFgGhHosuxX%])/s';

	/**
	 * The widest width or precision a translation may ask for. PHP throws
	 * above 2147483647 and runs out of memory long before that (a width of
	 * 1000000000 exhausted 256 MB); no real string pads that far.
	 */
	const MAX_WIDTH = 4096;

	/**
	 * Hook the plugin's own text domain. Idempotent.
	 *
	 * @return void
	 */
	public static function register() {
		if ( has_filter( 'gettext_vakanssi', array( __CLASS__, 'gettext' ) ) ) {
			return;
		}

		add_filter( 'gettext_vakanssi', array( __CLASS__, 'gettext' ), 10, 2 );
		add_filter( 'gettext_with_context_vakanssi', array( __CLASS__, 'gettext' ), 10, 2 );
		add_filter( 'ngettext_vakanssi', array( __CLASS__, 'ngettext' ), 10, 4 );
		add_filter( 'ngettext_with_context_vakanssi', array( __CLASS__, 'ngettext' ), 10, 4 );
	}

	/**
	 * `gettext_vakanssi` / `gettext_with_context_vakanssi`.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Original text.
	 * @return string
	 */
	public static function gettext( $translation, $text ) {
		return self::is_safe( $translation, array( $text ) ) ? $translation : $text;
	}

	/**
	 * `ngettext_vakanssi` / `ngettext_with_context_vakanssi`.
	 *
	 * @param string $translation Translated text.
	 * @param string $single      Original singular form.
	 * @param string $plural      Original plural form.
	 * @param int    $number      The number the form was chosen for.
	 * @return string
	 */
	public static function ngettext( $translation, $single, $plural, $number ) {
		if ( self::is_safe( $translation, array( $single, $plural ) ) ) {
			return $translation;
		}

		return 1 === (int) $number ? $single : $plural;
	}

	/**
	 * Whether sprintf() can format the translation with the arguments the
	 * code passes for the original.
	 *
	 * The code passes as many arguments as the original needs, of the types
	 * it needs. A plural pair shares one call, so it passes what the larger
	 * form needs. An original with no `%`, or one that is not a valid format
	 * string, is not passed to sprintf() as far as can be told, so its
	 * translation is left as it is.
	 *
	 * @param mixed    $translation Translated text.
	 * @param string[] $originals   Original form(s).
	 * @return bool
	 */
	public static function is_safe( $translation, array $originals ) {
		if ( ! is_string( $translation ) || false === strpos( $translation, '%' ) || in_array( $translation, $originals, true ) ) {
			return true;
		}

		$have = 0;
		foreach ( $originals as $original ) {
			$needed = self::arguments_needed( (string) $original );
			// A form that is no format string this parser reads (a literal
			// "Rate %", or a `*` width) means the pair is not ours to judge.
			if ( $needed < 0 ) {
				return true;
			}
			$have = max( $have, $needed );
		}
		// An original with no `%` at all is not passed to sprintf(); one of
		// only `%%` still is, so its translation is judged.
		if ( 0 === $have && ! self::has_percent( $originals ) ) {
			return true;
		}

		$need = self::arguments_needed( $translation );

		return $need >= 0 && $need <= $have;
	}

	/**
	 * Whether any of the strings contains a `%`.
	 *
	 * @param string[] $strings Strings.
	 * @return bool
	 */
	private static function has_percent( array $strings ) {
		foreach ( $strings as $string ) {
			if ( false !== strpos( (string) $string, '%' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How many arguments sprintf() needs for a format string, or -1 when it
	 * would reject the format itself.
	 *
	 * @param string $format Format string.
	 * @return int
	 */
	public static function arguments_needed( $format ) {
		$format     = (string) $format;
		$sequential = 0;
		$highest    = 0;
		$offset     = 0;

		while ( false !== ( $at = strpos( $format, '%', $offset ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- walking every % in turn.
			if ( ! preg_match( self::SPECIFIER, $format, $match, 0, $at ) ) {
				return -1;
			}
			$offset = $at + strlen( $match[0] );

			// Only a bare `%%` is a free literal percent: PHP gives a `%`
			// conversion with any modifier (`%5%`, `% %`, `%1$%`) an argument.
			if ( '%%' === $match[0] ) {
				continue;
			}

			// A `*` width or precision reads its value from an argument, and
			// PHP throws unless that argument is an integer of the right size:
			// which argument it reads, and its type, cannot be known from the
			// string. No string of this plugin uses one, so any `*` is refused.
			// A written width past MAX_WIDTH would throw or exhaust memory.
			foreach ( array( 2, 3 ) as $part ) {
				if ( ! isset( $match[ $part ] ) || '' === $match[ $part ] ) {
					continue;
				}
				if ( '*' === $match[ $part ] ) {
					return -1;
				}
				$digits = ltrim( $match[ $part ], '0' );
				if ( strlen( $digits ) > 4 || (int) $digits > self::MAX_WIDTH ) {
					return -1;
				}
			}

			if ( '' !== $match[1] ) {
				$position = (int) $match[1];
				if ( $position < 1 ) {
					return -1;
				}
				$highest = max( $highest, $position );
			} else {
				++$sequential;
			}
		}

		return max( $highest, $sequential );
	}
}
