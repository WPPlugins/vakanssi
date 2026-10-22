<?php
/**
 * Whether a typed name has anything a reader can see.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PHP's trim() strips only ASCII whitespace, so a name made of a no-break
 * space (U+00A0), an ideographic space (U+3000) or a zero-width space
 * (U+200B) passed every "is it blank?" check and saved an invisible name.
 * trim() cannot be taught otherwise: its character mask is BYTES, and a
 * multibyte mask strips Hebrew and other UTF-8 text byte by byte.
 *
 * So this asks the opposite question with a `/u` regex: is there at least one
 * character that is NOT blank? Blank is:
 *
 *   - `\s` and `\p{Z}`: ASCII whitespace plus every Unicode space, line and
 *     paragraph separator (U+00A0, U+1680, U+2000-U+200A, U+2028, U+2029,
 *     U+202F, U+205F, U+3000). `\p{Z}` is named as well as `\s` so the
 *     class does not rest on whether `\s` is Unicode-aware under `/u`.
 *   - `\p{Cc}`: control characters, which have no glyph.
 *   - `\p{Cf}`: format characters, which have no glyph of their own: U+200B
 *     to U+200F, U+2060 to U+2064, U+FEFF, the bidi controls, the soft hyphen.
 *   - The Hangul fillers (U+115F, U+1160, U+3164, U+FFA0) and the blank
 *     Braille pattern (U+2800): letters and symbols by category, but drawn
 *     as empty space.
 *   - Marks that only change how a neighbour is drawn and have no glyph
 *     alone: the combining grapheme joiner (U+034F), the Khmer inherent
 *     vowels (U+17B4, U+17B5), the Mongolian variation selectors (U+180B to
 *     U+180F), the variation selectors (U+FE00 to U+FE0F) and the tag and
 *     supplementary-selector plane block (U+E0000 to U+E0FFF). After a
 *     visible character they are fine: "\u{2764}\u{FE0F}" is a name.
 *
 * The stage editor's browser check (assets/js/settings-pipeline.js) uses the
 * same class, so the field and the server agree.
 *
 * WP-free, so the unit suite can call it.
 */
final class VisibleText {

	/**
	 * The blank characters, as a PCRE character-class body for a `/u` regex.
	 */
	const BLANK_CLASS = '\s\p{Z}\p{Cc}\p{Cf}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}\x{034F}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{FE00}-\x{FE0F}\x{E0000}-\x{E0FFF}';

	/**
	 * Whether the text has at least one visible character.
	 *
	 * Invalid UTF-8 makes preg_match() return false; that is "no", so a
	 * malformed name is refused rather than waved through as visible.
	 *
	 * @param mixed $text Text to test.
	 * @return bool
	 */
	public static function has_visible( $text ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return false;
		}

		return 1 === preg_match( '/[^' . self::BLANK_CLASS . ']/u', $text );
	}
}
