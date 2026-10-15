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
