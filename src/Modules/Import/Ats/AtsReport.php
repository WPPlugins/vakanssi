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
 * out, as Line, Outcome, Reason, Candidate and CV (what the CV zip held for
 * the row). It names people, so it never goes to ImportLog (which keeps
 * PII-free totals) and is downloaded only through the nonce- and
 * capability-checked handler.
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
	 * Whether a report file can be opened for writing: the file itself when
	 * it exists, else its folder. A path that cannot (a full or read-only
	 * disk, a folder that went away) is answered with false by the callers,
	 * as they expect: PHP's own warning from fopen() would be printed on the
	 * admin-post page before the redirect that tells the admin what happened.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function can_write( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- a private report in protected storage; this only asks whether fopen() would fail.
		return is_file( $path ) ? is_writable( $path ) : is_dir( dirname( $path ) ) && is_writable( dirname( $path ) );
	}

	/**
	 * Start (or restart) a report file with its header row.
	 *
	 * @param string $path    Absolute path in storage.
	 * @param bool   $with_cv Whether the import has a CV zip, and so a CV column.
	 * @return bool
	 */
	public static function start( $path, $with_cv = false ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- a private report in protected storage, written as CSV rows.
		$out = self::can_write( $path ) ? fopen( $path, 'wb' ) : false;
		if ( false === $out ) {
			return false;
		}
		// Byte order mark, so spreadsheets read UTF-8.
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, self::header( $with_cv ), ',', '"', '' );
		fclose( $out );
		chmod( $path, 0600 );
		// phpcs:enable

		return true;
	}

	/**
	 * Append rows.
	 *
	 * @param string                                                                 $path Absolute path.
	 * @param array<int, array{0: int, 1: string, 2: string, 3: string, 4?: string}> $rows Line, outcome, reason, candidate, and the CV outcome ('' when there is none).
	 * @param bool                                                                   $with_cv Whether the report has a CV column.
	 * @return void
	 */
	public static function append( $path, array $rows, $with_cv = false ) {
		if ( array() === $rows || ! is_file( $path ) ) {
			return;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- appending CSV rows to a private report in protected storage.
		$out = self::can_write( $path ) ? fopen( $path, 'ab' ) : false;
		if ( false === $out ) {
			return;
		}
		foreach ( $rows as $row ) {
			fputcsv( $out, Csv::escape_row( array_slice( array_pad( array_values( $row ), count( self::header( $with_cv ) ), '' ), 0, count( self::header( $with_cv ) ) ) ), ',', '"', '' );
		}
		fclose( $out );
		// phpcs:enable
	}

	/**
	 * Give rows of a finished report their final CV outcome, keeping one line
	 * for each CSV line in line order: a row that has a line gets the label in
	 * its CV cell (and the reason added once); one that has none gets a line.
	 * The report is read once, in order, and copied through a second file in
	 * storage, which is deleted by the caller.
	 *
	 * @param string             $path   The report (with its CV column).
	 * @param string             $tmp    A new path in storage for the copy.
	 * @param array<int, string> $rows   CSV line => candidate name.
	 * @param string             $label  CV cell.
	 * @param string             $reason Reason that the CV is not attached.
	 * @return bool Whether the report was rewritten.
	 */
	public static function relabel( $path, $tmp, array $rows, $label, $reason ) {
		if ( array() === $rows || ! is_file( $path ) ) {
			return true;
		}
		ksort( $rows );
		$reader = new AtsReader( $path, ',', 0, 0, count( self::header( true ) ) );
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- a private copy of the report in protected storage.
		$out = self::can_write( $tmp ) ? fopen( $tmp, 'wb' ) : false;
		if ( false === $out ) {
			$reader->close();
			return false;
		}
		chmod( $tmp, 0600 );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, self::header( true ), ',', '"', '' );
		$reader->next(); // Header.
		$put = static function ( $line, $name ) use ( $out, $label, $reason ) {
			fputcsv( $out, Csv::escape_row( array( (int) $line, __( 'Will be imported', 'vakanssi' ), $reason, $name, $label ) ), ',', '"', '' );
		};
		// phpcs:enable
		$line = null;
		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- streamed read.
		while ( null !== ( $row = $reader->next() ) ) {
			$line = (int) $row['cells'][0];
			// A row whose line a fix names, but that comes first in the file.
			foreach ( $rows as $at => $name ) {
				if ( $at >= $line ) {
					break;
				}
				$put( $at, $name );
				unset( $rows[ $at ] );
			}
			$cells = $row['cells'];
			if ( isset( $rows[ $line ] ) ) {
				$cells[4] = $label;
				if ( false === strpos( $cells[2], $reason ) ) {
					$cells[2] = trim( $cells[2] . ' ' . $reason );
				}
				unset( $rows[ $line ] );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the private copy above; cells were guarded when first written.
			fputcsv( $out, $cells, ',', '"', '' );
		}
		$reader->close();
		foreach ( $rows as $at => $name ) {
			$put( $at, $name );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the private copy above.
		$ok = fclose( $out );
		// A copy over the report keeps its name, so the state that names it stays right.
		return $ok && copy( $tmp, $path );
	}

	/**
	 * The first data rows of a report, for the screen, each cell as it was
	 * before the formula guard. Every row has the CV cell, empty in a report
	 * that has no such column.
	 *
	 * @param string $path  Absolute path.
	 * @param int    $count Rows.
	 * @return array<int, string[]>
	 */
	public static function head( $path, $count = self::SCREEN_ROWS ) {
		if ( ! is_file( $path ) ) {
			return array();
		}
		$reader = new AtsReader( $path, ',', 0, 0, count( self::header( true ) ) );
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
	 * The header row: the CV column is there only when the import has a CV
	 * zip, so a report with none reads as it always has.
	 *
	 * @param bool $with_cv Whether the import has a CV zip.
	 * @return string[]
	 */
	public static function header( $with_cv = false ) {
		$header = array( __( 'Line', 'vakanssi' ), __( 'Outcome', 'vakanssi' ), __( 'Reason', 'vakanssi' ), __( 'Candidate', 'vakanssi' ) );
		if ( $with_cv ) {
			$header[] = __( 'CV', 'vakanssi' );
		}

		return $header;
	}
}
