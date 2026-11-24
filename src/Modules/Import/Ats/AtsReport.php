<?php
/**
 * The per-row report of an ATS candidate import.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

use Vakanssi\Support\Csv;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A CSV in protected storage next to the upload, with the same protection and
 * lifetime: one line per row that was skipped or imported with something left
 * out, as Line, Outcome, Reason, Candidate. It names people, so it never goes
 * to ImportLog (which keeps PII-free totals) and is downloaded only through
 * the nonce- and capability-checked handler.
 *
 * Every cell is written through Support\Csv's formula guard: the file is
 * meant to be opened in a spreadsheet, and a name like `=HYPERLINK(...)`
 * from the other system would otherwise run there. The screen shows the
 * cells as typed ({@see head()} takes the guard off again).
 *
 * Written and read with no escape character (RFC 4180: a quote inside a
 * cell is doubled), so a backslash before a quote is just text both ways.
 */
final class AtsReport {

	/**
	 * Rows shown on screen.
	 */
	const SCREEN_ROWS = 50;

	/**
	 * Start (or restart) a report file with its header row.
	 *
	 * @param string $path Absolute path in storage.
	 * @return bool
	 */
	public static function start( $path ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- a private report in protected storage, written as CSV rows.
		$out = fopen( $path, 'wb' );
		if ( false === $out ) {
			return false;
		}
		// Byte order mark, so spreadsheets read UTF-8.
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, self::header(), ',', '"', '' );
		fclose( $out );
		chmod( $path, 0600 );
		// phpcs:enable

		return true;
	}

	/**
	 * Append rows.
	 *
	 * @param string                                                     $path Absolute path.
	 * @param array<int, array{0: int, 1: string, 2: string, 3: string}> $rows Line, outcome, reason, candidate.
	 * @return void
	 */
	public static function append( $path, array $rows ) {
		if ( array() === $rows || ! is_file( $path ) ) {
			return;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- appending CSV rows to a private report in protected storage.
		$out = fopen( $path, 'ab' );
		if ( false === $out ) {
			return;
		}
		foreach ( $rows as $row ) {
			fputcsv( $out, Csv::escape_row( array_values( $row ) ), ',', '"', '' );
		}
		fclose( $out );
		// phpcs:enable
	}

	/**
	 * The first data rows of a report, for the screen, each cell as it was
	 * before the formula guard.
	 *
	 * @param string $path  Absolute path.
	 * @param int    $count Rows.
	 * @return array<int, string[]>
	 */
	public static function head( $path, $count = self::SCREEN_ROWS ) {
		if ( ! is_file( $path ) ) {
			return array();
		}
		$reader = new AtsReader( $path, ',', 0, 0, 4 );
		$reader->next(); // Header.
		$rows = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$row = $reader->next();
			if ( null === $row ) {
				break;
			}
			$rows[] = array_map( array( self::class, 'unguard' ), $row['cells'] );
		}
		$reader->close();

		return $rows;
	}

	/**
	 * A report cell without the formula guard {@see Csv::escape_cell()}
	 * added: the apostrophe goes only when the guard would add it to the
	 * rest, so a value that really starts with one is kept.
	 *
	 * @param string $cell Cell as read.
	 * @return string
	 */
	public static function unguard( $cell ) {
		$cell = (string) $cell;
		if ( strlen( $cell ) > 1 && "'" === $cell[0] && Csv::escape_cell( substr( $cell, 1 ) ) === $cell ) {
			return substr( $cell, 1 );
		}

		return $cell;
	}

	/**
	 * The header row.
	 *
	 * @return string[]
	 */
	public static function header() {
		return array( __( 'Line', 'vakanssi' ), __( 'Outcome', 'vakanssi' ), __( 'Reason', 'vakanssi' ), __( 'Candidate', 'vakanssi' ) );
	}
}
