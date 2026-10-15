<?php
/**
 * CSV cell hardening.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Escapes CSV cells against spreadsheet formula injection.
 *
 * Candidate-supplied values (names, emails, sources) can start with `=`, `+`,
 * `-` or `@`; Excel and Google Sheets execute such cells as formulas when the
 * file is opened. Prefixing a single quote forces text interpretation.
 * WP-free so it stays unit-testable.
 */
final class Csv {

	/**
	 * Escape one cell value.
	 *
	 * @param mixed $value Raw cell value.
	 * @return string Safe cell value.
	 */
	public static function escape_cell( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}
		if ( in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $value;
		}

		// A formula behind leading blanks is escaped too, in case a spreadsheet
		// skips them: spaces, line breaks, other control characters, a no-break
		// space, a soft hyphen, a byte-order mark, or a zero-width or
		// text-direction mark. A decoded `&#32;=1+1` from the public form
		// arrives exactly like that.
		$start = preg_replace( '/^[\s\x00-\x1F\x7F\x{00A0}\x{00AD}\x{061C}\x{FEFF}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}]+/u', '', $value );
		if ( null === $start ) {
			// Not valid UTF-8: fall back to stripping ASCII blanks and controls.
			$start = ltrim( $value, " \t\n\r\0\x0B\x0C" );
		}
		if ( '' !== $start && $start !== $value && in_array( $start[0], array( '=', '+', '-', '@' ), true ) ) {
			return "'" . $value;
		}

		return $value;
	}

	/**
	 * Escape every cell in a row.
	 *
	 * @param array<int|string, mixed> $row Row of cells.
	 * @return array<int|string, string>
	 */
	public static function escape_row( array $row ) {
		return array_map( array( __CLASS__, 'escape_cell' ), $row );
	}
}
